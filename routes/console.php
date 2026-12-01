<?php

use App\Models\ConfiguracaoCobranca;
use App\Services\DataHoraService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('cobrancas:gerar --automatica')
    ->cron('* 8-23 * * *')
    ->timezone('America/Sao_Paulo')
    ->when(fn (): bool => ConfiguracaoCobranca::precisaGerarHoje(app(DataHoraService::class)->agora()->toDateString()))
    ->withoutOverlapping();
Schedule::command('cobrancas:processar-fila --continuo')
    ->everyMinute()
    ->timezone('America/Sao_Paulo')
    ->withoutOverlapping();
