<?php

namespace App\Console\Commands;

use App\Services\EmissorDeCobrancas;
use App\Services\Inter\ExcecaoInter;
use Illuminate\Console\Command;
use Throwable;

class ProcessarFilaDeEmissoes extends Command
{
    protected $signature = 'cobrancas:processar-fila
        {--lote= : Quantidade máxima por etapa (PDFs e novas emissões)}
        {--continuo : Processa ondas sucessivas dentro da janela de execução do cron}';

    protected $description = 'Processa um lote da fila: conclui boletos emitidos e solicita novas cobranças ao Banco Inter';

    public function handle(): int
    {
        $opcaoLote = $this->option('lote');
        $tamanhoLote = is_numeric($opcaoLote)
            ? max(1, (int) $opcaoLote)
            : EmissorDeCobrancas::TAMANHO_LOTE;

        try {
            $emissor = $this->laravel->make(EmissorDeCobrancas::class);
            $resumo = $this->option('continuo')
                ? $emissor->processarJanela($tamanhoLote)
                : $emissor->processarLote($tamanhoLote);
        } catch (Throwable $excecao) {
            $inter = $this->excecaoInter($excecao);

            if ($inter === null) {
                throw $excecao;
            }

            $this->components->error($inter->getMessage());

            return self::FAILURE;
        }

        if ($resumo === null) {
            $this->line('Fila vazia.');

            return self::SUCCESS;
        }

        $this->line('Emitidas: '.$resumo['emitidas']);
        $this->line('E-mails enviados: '.$resumo['enviadas']);
        $this->line('Aguardando o boleto: '.$resumo['aguardando']);
        $this->line('Falhas: '.$resumo['falhas']);

        return self::SUCCESS;
    }

    private function excecaoInter(Throwable $excecao): ?ExcecaoInter
    {
        while (! $excecao instanceof ExcecaoInter) {
            $anterior = $excecao->getPrevious();

            if (! $anterior instanceof Throwable) {
                return null;
            }

            $excecao = $anterior;
        }

        return $excecao;
    }
}
