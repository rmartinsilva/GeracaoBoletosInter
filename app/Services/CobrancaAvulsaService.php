<?php

namespace App\Services;

use App\Enums\SituacaoCliente;
use App\Enums\SituacaoLancamento;
use App\Exceptions\RegraNegocioException;
use App\Models\FilaEmissao;
use App\Models\Lancamento;
use App\Repositories\Contracts\ClienteRepositoryInterface;
use App\Repositories\Contracts\LancamentoRepositoryInterface;
use App\Services\Inter\Contracts\CobrancaInterInterface;
use App\Services\Inter\ExcecaoInter;
use Illuminate\Database\Eloquent\Collection;

class CobrancaAvulsaService
{
    public function __construct(
        private ClienteRepositoryInterface $clientes,
        private LancamentoRepositoryInterface $lancamentos,
        private DataHoraService $dataHora,
    ) {}

    /**
     * @return Collection<int, Lancamento>
     */
    public function listar(int $clienteId): Collection
    {
        return $this->lancamentos->listarAvulsas($clienteId);
    }

    /**
     * Grava a cobrança e pede o boleto na hora.
     *
     * @return array{emitidas: int, enviadas: int, aguardando: int, falhas: int}
     */
    public function criar(int $clienteId, string $descricao, string $valor, string $vencimento): array
    {
        $cliente = $this->clientes->buscarPorId($clienteId);

        if ($cliente === null) {
            throw new RegraNegocioException('Cliente não encontrado.');
        }

        if (($cliente->situacao ?? SituacaoCliente::Ativo->value) !== SituacaoCliente::Ativo->value) {
            throw new RegraNegocioException('Cliente inativo não recebe cobrança nova. Reative o cliente antes.');
        }

        $lancamento = $this->lancamentos->criarAvulsa($clienteId, $descricao, $valor, $vencimento);

        return app(EmissorDeCobrancas::class)->emitirLancamento($lancamento);
    }

    /**
     * Registra o pagamento de uma cobrança avulsa em aberto e baixa o boleto no Banco Inter quando já emitido.
     *
     * @return array{baixa_inter: bool, aviso_inter: ?string}
     */
    public function registrarPagamento(int $clienteId, int $lancamentoId, string $dataPagamento): array
    {
        $lancamento = $this->avulsaAberta(
            $clienteId,
            $lancamentoId,
            'Só é possível registrar pagamento de uma cobrança avulsa em aberto.',
        );

        $this->lancamentos->marcarPago(
            $lancamento,
            $this->dataHora->paraUtc($dataPagamento.' 00:00:00'),
        );

        return $this->baixarBoletoNoInter($lancamento, 'Pago fora do boleto');
    }

    /**
     * Cancela uma cobrança avulsa em aberto e cancela o boleto no Banco Inter quando já emitido.
     *
     * @return array{baixa_inter: bool, aviso_inter: ?string}
     */
    public function cancelar(int $clienteId, int $lancamentoId): array
    {
        $lancamento = $this->avulsaAberta(
            $clienteId,
            $lancamentoId,
            'Só é possível cancelar uma cobrança avulsa em aberto.',
        );

        $this->lancamentos->cancelar($lancamento);

        return $this->baixarBoletoNoInter($lancamento, 'Cancelado no painel');
    }

    private function avulsaAberta(int $clienteId, int $lancamentoId, string $mensagem): Lancamento
    {
        $lancamento = $this->lancamentos->buscarAvulsaDoCliente($clienteId, $lancamentoId);

        if ($lancamento === null) {
            throw new RegraNegocioException('Cobrança avulsa não encontrada.');
        }

        if ($lancamento->situacao !== SituacaoLancamento::Aberto) {
            throw new RegraNegocioException($mensagem);
        }

        return $lancamento;
    }

    /**
     * @return array{baixa_inter: bool, aviso_inter: ?string}
     */
    private function baixarBoletoNoInter(Lancamento $lancamento, string $motivo): array
    {
        FilaEmissao::query()
            ->where('lancamento_id', $lancamento->id)
            ->whereNull('processado_em')
            ->update([
                'reservado_em' => null,
                'prioridade' => false,
                'processado_em' => now(),
            ]);

        if ($lancamento->codigo_solicitacao === null) {
            return ['baixa_inter' => false, 'aviso_inter' => null];
        }

        try {
            $cobranca = app(CobrancaInterInterface::class);
        } catch (ExcecaoInter) {
            return ['baixa_inter' => false, 'aviso_inter' => null];
        }

        try {
            $cobranca->cancelar($lancamento->codigo_solicitacao, $motivo);
        } catch (ExcecaoInter $excecao) {
            return ['baixa_inter' => false, 'aviso_inter' => $excecao->getMessage()];
        }

        return ['baixa_inter' => true, 'aviso_inter' => null];
    }
}
