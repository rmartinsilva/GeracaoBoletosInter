<?php

namespace App\Services;

use App\DTO\Inter\EmitirCobrancaDTO;
use App\Enums\SituacaoLancamento;
use App\Exceptions\RegraNegocioException;
use App\Mail\CobrancaEmitida;
use App\Mail\FalhaCobranca;
use App\Models\Assinatura;
use App\Models\Cliente;
use App\Models\ConfiguracaoCobranca;
use App\Models\FilaEmissao;
use App\Models\Lancamento;
use App\Repositories\Contracts\AssinaturaRepositoryInterface;
use App\Repositories\Contracts\LancamentoRepositoryInterface;
use App\Services\Inter\Contracts\CobrancaInterInterface;
use App\Services\Inter\ExcecaoInter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * No dia de geração coloca os boletos da assinatura na fila e processa em lotes.
 * A cada interação da fila, recupera o PDF e envia o e-mail de até 5 cobranças já solicitadas
 * e já pede ao Banco Inter um novo lote de até 5 emissões novas.
 * Cobrança de assinatura que já falhou é tentada de novo em qualquer dia.
 */
class EmissorDeCobrancas
{
    public const TAMANHO_LOTE = 5;

    private const DIAS_AGENDA = 30;

    private const DIAS_RECUPERACAO_AUTOMATICA = 7;

    private const TEMPO_MAXIMO_LOTE_SEGUNDOS = 50;

    private const TEMPO_MAXIMO_JANELA_SEGUNDOS = 45;

    private const PAUSA_ENTRE_ONDAS_SEGUNDOS = 3;

    private const PAUSA_EMISSAO_IMEDIATA_SEGUNDOS = 2;

    private const TENTATIVAS_PDF_IMEDIATO = 2;

    private const ESPERA_ERRO_TEMPORARIO_MINUTOS = 5;

    public function __construct(
        private AssinaturaRepositoryInterface $assinaturas,
        private LancamentoRepositoryInterface $lancamentos,
        private PlanejadorDeLancamentos $planejador,
        private DataHoraService $dataHora,
        private CobrancaInterInterface $cobranca,
        private CorpoEmailCobranca $corpoEmail,
    ) {}

    /**
     * @return array{enfileiradas: int, falhas: int}
     */
    public function executar(): array
    {
        $hoje = $this->dataHora->agora()->toDateString();

        return $this->executarParaDias([$hoje], $hoje);
    }

    /**
     * Roda a geração automática uma única vez por dia (e recupera dias anteriores perdidos pelo cron).
     *
     * @return array{enfileiradas: int, falhas: int}|null
     */
    public function executarAutomatica(): ?array
    {
        $hoje = $this->dataHora->agora()->toDateString();
        $configuracao = ConfiguracaoCobranca::atual();
        $ultima = $configuracao->ultima_geracao_automatica?->toDateString();

        if ($ultima !== null && $ultima >= $hoje) {
            return null;
        }

        $dias = $this->diasPendentes($ultima, $hoje);
        $resumo = $this->executarParaDias($dias, $hoje);

        $configuracao->update(['ultima_geracao_automatica' => $hoje]);

        return $resumo;
    }

    /**
     * Processa em uma interação até $tamanhoLote cobranças já solicitadas (PDF/e-mail)
     * e já solicita até $tamanhoLote novas emissões ao banco. Null quando não há nada pronto.
     *
     * @return array{emitidas: int, enviadas: int, aguardando: int, falhas: int}|null
     */
    public function processarLote(int $tamanhoLote = self::TAMANHO_LOTE): ?array
    {
        $tamanhoLote = max(1, $tamanhoLote);

        FilaEmissao::query()
            ->whereNull('processado_em')
            ->whereNotNull('reservado_em')
            ->where('reservado_em', '<=', now()->subMinutes(2))
            ->update(['reservado_em' => null]);

        $this->reabrirAguardandoBoleto();

        $totais = ['emitidas' => 0, 'enviadas' => 0, 'aguardando' => 0, 'falhas' => 0];
        $visitados = [];
        $inicioExecucao = microtime(true);

        foreach ([true, false] as $jaSolicitada) {
            for ($indice = 0; $indice < $tamanhoLote; $indice++) {
                if ($visitados !== [] && (microtime(true) - $inicioExecucao) >= self::TEMPO_MAXIMO_LOTE_SEGUNDOS) {
                    return $totais;
                }

                $item = $this->reservarProxima($jaSolicitada, $visitados);

                if ($item === null) {
                    break;
                }

                $visitados[] = $item->id;
                $this->processarItemDaFila($item, $totais);
            }
        }

        return $visitados === [] ? null : $totais;
    }

    /**
     * Processa ondas sucessivas de lotes de $tamanhoLote dentro da janela de tempo do cron,
     * aguardando alguns segundos entre ondas para já baixar os PDFs recém-gerados e enviar os e-mails.
     *
     * @return array{emitidas: int, enviadas: int, aguardando: int, falhas: int}|null
     */
    public function processarJanela(
        int $tamanhoLote = self::TAMANHO_LOTE,
        int $segundosMaximos = self::TEMPO_MAXIMO_JANELA_SEGUNDOS,
    ): ?array {
        $inicio = microtime(true);
        $acumulado = ['emitidas' => 0, 'enviadas' => 0, 'aguardando' => 0, 'falhas' => 0];
        $executouAlgumaOnda = false;

        while (true) {
            $resumo = $this->processarLote($tamanhoLote);

            if ($resumo !== null) {
                $executouAlgumaOnda = true;
                $acumulado['emitidas'] += $resumo['emitidas'];
                $acumulado['enviadas'] += $resumo['enviadas'];
                $acumulado['falhas'] += $resumo['falhas'];
                $acumulado['aguardando'] = $this->contarAguardandoNaFila();
            }

            if ((microtime(true) - $inicio) >= $segundosMaximos) {
                break;
            }

            if (! $this->haTrabalhoParaProximaOnda()) {
                break;
            }

            $this->pausar(self::PAUSA_ENTRE_ONDAS_SEGUNDOS);
        }

        return $executouAlgumaOnda ? $acumulado : null;
    }

    /**
     * @return array{emitidas: int, enviadas: int, aguardando: int, falhas: int}|null
     */
    public function processarProxima(): ?array
    {
        return $this->processarLote();
    }

    /**
     * @param  list<string>  $dias
     * @return array{enfileiradas: int, falhas: int}
     */
    private function executarParaDias(array $dias, string $hoje): array
    {
        $resumo = ['enfileiradas' => 0, 'falhas' => 0];
        $vistos = [];
        $agora = now();
        $assinaturas = $this->assinaturas->listarAtivas();

        foreach ($assinaturas as $assinatura) {
            if ($assinatura->dia_geracao === null) {
                $resumo['falhas']++;

                continue;
            }

            foreach ($dias as $dia) {
                $lancamento = $this->lancamentoDoDia(
                    $assinatura,
                    $dia,
                    $dia < $hoje ? $hoje : null,
                );

                if ($lancamento === null || isset($vistos[$lancamento->id])) {
                    continue;
                }

                $vistos[$lancamento->id] = true;
                $this->enfileirar($lancamento, $agora, $resumo);
            }
        }

        foreach ([$this->lancamentos->pendentesDeEmail(), $this->lancamentos->avulsosEmAberto(), $this->lancamentos->assinaturasComFalhaDeEmissao()] as $pendencias) {
            foreach ($pendencias as $lancamento) {
                if (isset($vistos[$lancamento->id])) {
                    continue;
                }

                $vistos[$lancamento->id] = true;
                $this->enfileirar($lancamento, $agora, $resumo);
            }
        }

        return $resumo;
    }

    /**
     * @return list<string>
     */
    private function diasPendentes(?string $ultima, string $hoje): array
    {
        if ($ultima === null) {
            return [$hoje];
        }

        $atual = CarbonImmutable::parse($ultima)->addDay()->startOfDay();
        $fim = CarbonImmutable::parse($hoje)->startOfDay();
        $minimo = $fim->subDays(self::DIAS_RECUPERACAO_AUTOMATICA);

        if ($atual->lt($minimo)) {
            $atual = $minimo;
        }

        $dias = [];

        while ($atual->lte($fim)) {
            $dias[] = $atual->toDateString();
            $atual = $atual->addDay();
        }

        return $dias === [] ? [$hoje] : $dias;
    }

    /**
     * @param  array{emitidas: int, enviadas: int, aguardando: int, falhas: int}  $totais
     */
    private function processarItemDaFila(FilaEmissao $item, array &$totais): void
    {
        $resumo = ['emitidas' => 0, 'enviadas' => 0, 'aguardando' => 0, 'falhas' => 0, 'erro_temporario' => null];
        $lancamento = $item->lancamento;

        if ($lancamento !== null) {
            $this->processar($lancamento, $resumo);
        }

        $totais['emitidas'] += $resumo['emitidas'];
        $totais['enviadas'] += $resumo['enviadas'];
        $totais['aguardando'] += $resumo['aguardando'];
        $totais['falhas'] += $resumo['falhas'];

        if ($resumo['aguardando'] > 0) {
            if ($lancamento !== null && $item->created_at !== null && $item->created_at->lte(now()->subHours(6))) {
                $mensagem = is_string($resumo['erro_temporario'])
                    ? $resumo['erro_temporario']
                    : 'O boleto continuou em processamento no Banco Inter.';
                $this->notificarFalha($lancamento, $mensagem);
                $item->update([
                    'reservado_em' => null,
                    'prioridade' => false,
                    'processado_em' => now(),
                ]);

                return;
            }

            $proximaTentativa = match (true) {
                $resumo['erro_temporario'] !== null => now()->addMinutes(self::ESPERA_ERRO_TEMPORARIO_MINUTOS),
                $resumo['emitidas'] > 0 => now()->addSeconds(self::PAUSA_ENTRE_ONDAS_SEGUNDOS),
                default => now()->addMinute(),
            };

            $item->update([
                'reservado_em' => null,
                'prioridade' => false,
                'disponivel_em' => $proximaTentativa,
            ]);

            return;
        }

        $item->update([
            'reservado_em' => null,
            'prioridade' => false,
            'processado_em' => now(),
        ]);
    }

    /**
     * @param  array{enfileiradas: int, falhas: int}  $resumo
     */
    private function enfileirar(Lancamento $lancamento, Carbon $quando, array &$resumo): void
    {
        if ($lancamento->situacao !== SituacaoLancamento::Aberto || $lancamento->email_enviado_em !== null) {
            return;
        }

        $existente = FilaEmissao::query()->where('lancamento_id', $lancamento->id)->first();

        if ($existente !== null && $existente->processado_em === null) {
            return;
        }

        $this->salvarNaFila($lancamento, $quando);

        $resumo['enfileiradas']++;
    }

    /**
     * Cobrança já aceita pelo banco e ainda sem e-mail volta para a fila,
     * mesmo que a tentativa anterior tenha sido encerrada.
     */
    private function reabrirAguardandoBoleto(): void
    {
        foreach ($this->lancamentos->pendentesDeEmail() as $lancamento) {
            if ($lancamento->erro_emissao !== null) {
                continue;
            }

            $fila = FilaEmissao::query()->where('lancamento_id', $lancamento->id)->first();

            if ($fila !== null && $fila->processado_em === null) {
                continue;
            }

            $this->salvarNaFila($lancamento, now());
        }
    }

    private function salvarNaFila(Lancamento $lancamento, Carbon $quando): void
    {
        $fila = FilaEmissao::query()->firstOrNew(['lancamento_id' => $lancamento->id]);
        $fila->forceFill([
            'disponivel_em' => $quando,
            'prioridade' => false,
            'reservado_em' => null,
            'processado_em' => null,
            'created_at' => now(),
        ])->save();
    }

    /**
     * @param  list<int>  $ignorarIds
     */
    private function reservarProxima(bool $jaSolicitada, array $ignorarIds): ?FilaEmissao
    {
        return DB::transaction(function () use ($jaSolicitada, $ignorarIds): ?FilaEmissao {
            $escolhido = $this->escolherProxima($jaSolicitada, $ignorarIds);

            if ($escolhido === null) {
                return null;
            }

            $item = FilaEmissao::query()->lockForUpdate()->find($escolhido->id);

            if ($item === null || $item->processado_em !== null || $item->reservado_em !== null) {
                return null;
            }

            $item->update(['reservado_em' => now()]);

            return $item->load('lancamento');
        });
    }

    /**
     * Boleto que o banco já avisou como pronto fura a fila das cobranças já solicitadas.
     *
     * @param  list<int>  $ignorarIds
     */
    private function escolherProxima(bool $jaSolicitada, array $ignorarIds): ?FilaEmissao
    {
        $devidas = FilaEmissao::query()
            ->whereNull('processado_em')
            ->whereNull('reservado_em')
            ->where('disponivel_em', '<=', now())
            ->whereHas('lancamento', fn ($consulta) => $jaSolicitada
                ? $consulta->whereNotNull('codigo_solicitacao')
                : $consulta->whereNull('codigo_solicitacao'));

        if ($ignorarIds !== []) {
            $devidas->whereKeyNot($ignorarIds);
        }

        if ($jaSolicitada) {
            $devidas->orderByDesc('prioridade');
        }

        return $devidas
            ->orderBy('disponivel_em')
            ->orderBy('id')
            ->first();
    }

    private function haTrabalhoParaProximaOnda(): bool
    {
        return FilaEmissao::query()
            ->whereNull('processado_em')
            ->whereNull('reservado_em')
            ->where('disponivel_em', '<=', now()->addSeconds(self::PAUSA_ENTRE_ONDAS_SEGUNDOS))
            ->exists();
    }

    private function contarAguardandoNaFila(): int
    {
        return FilaEmissao::query()
            ->whereNull('processado_em')
            ->whereHas('lancamento', fn ($consulta) => $consulta->whereNotNull('codigo_solicitacao'))
            ->count();
    }

    private function pausar(int $segundos): void
    {
        if ($segundos <= 0) {
            return;
        }

        if (app()->runningUnitTests()) {
            if (Carbon::hasTestNow()) {
                Carbon::setTestNow(now()->addSeconds($segundos));
            }

            return;
        }

        sleep($segundos);
    }

    /**
     * Emite uma cobrança na hora (avulsa ou lançamento antecipado). Se o banco pedir alguns
     * segundos para gerar o PDF, faz novas consultas rápidas; se continuar em processamento, entra na fila.
     *
     * @return array{emitidas: int, enviadas: int, aguardando: int, falhas: int}
     */
    public function emitirLancamento(Lancamento $lancamento): array
    {
        $resumo = ['emitidas' => 0, 'enviadas' => 0, 'aguardando' => 0, 'falhas' => 0];
        $this->processar($lancamento, $resumo);

        for (
            $tentativa = 0;
            $tentativa < self::TENTATIVAS_PDF_IMEDIATO && $resumo['aguardando'] > 0 && $lancamento->codigo_solicitacao !== null;
            $tentativa++
        ) {
            if (! app()->runningUnitTests()) {
                sleep(self::PAUSA_EMISSAO_IMEDIATA_SEGUNDOS);
            }

            $resumo['aguardando'] = 0;
            $this->processar($lancamento->refresh(), $resumo);
        }

        if ($resumo['aguardando'] > 0) {
            $quando = isset($resumo['erro_temporario'])
                ? now()->addMinutes(self::ESPERA_ERRO_TEMPORARIO_MINUTOS)
                : now();
            $ignorado = ['enfileiradas' => 0, 'falhas' => 0];
            $this->enfileirar($lancamento->refresh(), $quando, $ignorado);

            unset($resumo['erro_temporario']);

            return $resumo;
        }

        unset($resumo['erro_temporario']);

        if ($resumo['enviadas'] > 0) {
            FilaEmissao::query()
                ->where('lancamento_id', $lancamento->id)
                ->whereNull('processado_em')
                ->update([
                    'reservado_em' => null,
                    'prioridade' => false,
                    'processado_em' => now(),
                ]);
        }

        return $resumo;
    }

    private function lancamentoDoDia(Assinatura $assinatura, string $dia, ?string $vencimentoMinimo = null): ?Lancamento
    {
        $periodo = $this->planejador->periodoDoDia(
            $assinatura->periodicidade,
            $assinatura->data_inicio->toDateString(),
            $assinatura->data_fim?->toDateString(),
            $assinatura->dia_vencimento,
            $assinatura->dia_geracao,
            $dia,
        );

        if ($periodo === null) {
            return null;
        }

        $existente = $this->lancamentos->buscarPorCompetencia($assinatura->id, $periodo['competencia']);

        if ($existente !== null) {
            return $existente;
        }

        if ($vencimentoMinimo !== null && $periodo['vencimento'] < $vencimentoMinimo) {
            return null;
        }

        return $this->lancamentos->criar(
            $assinatura->id,
            $periodo['competencia'],
            (string) $assinatura->valor,
            $periodo['vencimento'],
        );
    }

    /**
     * @param  array{emitidas: int, enviadas: int, aguardando: int, falhas: int}  $resumo
     */
    private function processar(Lancamento $lancamento, array &$resumo): void
    {
        $lancamento->loadMissing('assinatura.cliente', 'cliente');

        if ($lancamento->situacao !== SituacaoLancamento::Aberto || $lancamento->email_enviado_em !== null) {
            return;
        }

        try {
            if ($lancamento->codigo_solicitacao === null) {
                $this->emitir($lancamento);
                $resumo['emitidas']++;
            }

            $this->concluir($lancamento, $resumo);
        } catch (ExcecaoInter $excecao) {
            if ($lancamento->codigo_solicitacao !== null) {
                $this->lancamentos->registrarFalha($lancamento, null);
                $resumo['aguardando']++;

                return;
            }

            if ($excecao->ehTemporaria()) {
                $this->lancamentos->registrarFalha($lancamento, $excecao->getMessage());
                $resumo['aguardando']++;
                $resumo['erro_temporario'] = $excecao->getMessage();

                return;
            }

            $this->notificarFalha($lancamento, $excecao->getMessage());
            $resumo['falhas']++;
        } catch (RegraNegocioException $excecao) {
            $this->notificarFalha($lancamento, $excecao->getMessage());
            $resumo['falhas']++;
        } catch (Throwable $excecao) {
            report($excecao);
            $this->notificarFalha($lancamento, 'Não foi possível concluir a cobrança.');
            $resumo['falhas']++;
        }
    }

    private function emitir(Lancamento $lancamento): void
    {
        [$cliente] = $this->origem($lancamento);
        $pagador = $cliente->pagadorDaCobranca();

        $resposta = $this->cobranca->emitir(new EmitirCobrancaDTO(
            seuNumero: 'L'.str_pad((string) $lancamento->id, 14, '0', STR_PAD_LEFT),
            valorNominal: (string) $lancamento->valor,
            dataVencimento: $lancamento->vencimento->toDateString(),
            numDiasAgenda: self::DIAS_AGENDA,
            pagador: $pagador,
        ));

        $this->lancamentos->registrarSolicitacao($lancamento, $resposta['codigoSolicitacao']);
        $lancamento->refresh();
    }

    /**
     * @param  array{emitidas: int, enviadas: int, aguardando: int, falhas: int}  $resumo
     */
    private function concluir(Lancamento $lancamento, array &$resumo): void
    {
        $consulta = $this->cobranca->consultar((string) $lancamento->codigo_solicitacao);
        $situacao = $consulta['cobranca']['situacao'] ?? null;

        if ($situacao === 'FALHA_EMISSAO') {
            $this->notificarFalha($lancamento, 'O Banco Inter recusou a emissão desta cobrança.');
            $resumo['falhas']++;

            return;
        }

        if ($situacao === 'EM_PROCESSAMENTO') {
            $this->lancamentos->registrarFalha($lancamento, null);
            $resumo['aguardando']++;

            return;
        }

        $linha = $consulta['boleto']['linhaDigitavel'] ?? null;
        $pix = $consulta['pix']['pixCopiaECola'] ?? null;
        $nossoNumero = $consulta['boleto']['nossoNumero'] ?? null;

        if (! is_string($linha) || $linha === '') {
            $this->lancamentos->registrarFalha($lancamento, null);
            $resumo['aguardando']++;

            return;
        }

        try {
            $pdf = $this->cobranca->recuperarPdf((string) $lancamento->codigo_solicitacao);
        } catch (ExcecaoInter) {
            $this->lancamentos->registrarFalha($lancamento, null);
            $resumo['aguardando']++;

            return;
        }

        $caminho = 'boletos/'.$lancamento->id.'.pdf';
        Storage::disk('local')->put($caminho, $pdf);

        $lancamento->linha_digitavel = $linha;
        $lancamento->pix_copia_cola = is_string($pix) ? $pix : null;

        [$cliente, $descricao] = $this->origem($lancamento);
        $configuracao = ConfiguracaoCobranca::atual();
        $texto = $this->corpoEmail->montar(
            $configuracao->corpo_email,
            $cliente,
            $descricao,
            $lancamento,
        );

        $destinos = $cliente->emailsDeCobranca();

        if ($destinos === []) {
            throw new RegraNegocioException('O cliente '.$cliente->nome.' precisa de um e-mail para receber o boleto.');
        }

        $envio = Mail::to($destinos);
        $copia = is_string($configuracao->email_copia) ? mb_strtolower(trim($configuracao->email_copia)) : '';

        if ($copia !== '' && ! in_array($copia, $destinos, true)) {
            $envio->bcc($copia);
        }

        $envio->send(new CobrancaEmitida(
            texto: $texto,
            assunto: 'Cobrança: '.$descricao,
            caminhoPdf: $caminho,
        ));

        $this->lancamentos->registrarEnvio(
            $lancamento,
            $linha,
            is_string($pix) ? $pix : null,
            is_scalar($nossoNumero) ? (string) $nossoNumero : null,
            now(),
        );
        $resumo['enviadas']++;
    }

    /**
     * Grava a falha e avisa o responsável uma vez por motivo. O mesmo erro não gera outro e-mail.
     */
    private function notificarFalha(Lancamento $lancamento, string $mensagem): void
    {
        $jaAvisada = $lancamento->erro_emissao === $mensagem && $lancamento->falha_notificada_em !== null;

        $this->lancamentos->registrarFalha($lancamento, $mensagem);

        if ($jaAvisada) {
            return;
        }

        $destino = ConfiguracaoCobranca::atual()->email_falha;

        if (! is_string($destino) || $destino === '') {
            return;
        }

        [$cliente, $descricao] = $this->origem($lancamento);

        try {
            Mail::to($destino)->send(new FalhaCobranca(
                texto: implode("\n\n", [
                    'A cobrança não foi emitida.',
                    'Cliente: '.$cliente->nome,
                    'Cobrança: '.$descricao,
                    'Valor: R$ '.number_format((float) $lancamento->valor, 2, ',', '.'),
                    'Vencimento: '.$lancamento->vencimento->format('d/m/Y'),
                    'Motivo: '.$mensagem,
                ]),
                assunto: 'Falha na cobrança: '.$descricao,
            ));

            $this->lancamentos->registrarAvisoDeFalha($lancamento, now());
        } catch (Throwable $excecao) {
            report($excecao);
        }
    }

    /**
     * @return array{0: Cliente, 1: string}
     */
    private function origem(Lancamento $lancamento): array
    {
        $lancamento->loadMissing('assinatura.cliente', 'cliente');
        $assinatura = $lancamento->assinatura;

        if ($assinatura !== null) {
            return [$assinatura->cliente, $assinatura->descricao];
        }

        if ($lancamento->cliente === null) {
            throw new RegraNegocioException('A cobrança avulsa não tem cliente.');
        }

        return [$lancamento->cliente, (string) $lancamento->descricao];
    }
}
