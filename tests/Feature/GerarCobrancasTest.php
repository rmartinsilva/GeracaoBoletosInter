<?php

namespace Tests\Feature;

use App\Mail\CobrancaEmitida;
use App\Mail\FalhaCobranca;
use App\Models\Assinatura;
use App\Models\Cliente;
use App\Models\ConfiguracaoCobranca;
use App\Models\FilaEmissao;
use App\Models\Lancamento;
use App\Services\Inter\ConfiguracaoInter;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GerarCobrancasTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://cdpj-sandbox.partners.uatinter.co';

    private const CODIGO = '497f6eca-6276-4993-bfeb-53cbbbba6f08';

    private string $certificado;

    private string $chave;

    protected function setUp(): void
    {
        parent::setUp();

        $certificado = tempnam(sys_get_temp_dir(), 'inter-cert');
        $chave = tempnam(sys_get_temp_dir(), 'inter-chave');

        if ($certificado === false || $chave === false) {
            $this->fail('Não foi possível criar os arquivos temporários do certificado.');
        }

        $this->certificado = $certificado;
        $this->chave = $chave;
        file_put_contents($this->certificado, 'certificado');
        file_put_contents($this->chave, 'chave');

        config([
            'inter.ambiente' => 'sandbox',
            'inter.url_base' => self::BASE,
            'inter.client_id' => 'cliente-teste',
            'inter.client_secret' => 'segredo-teste',
            'inter.certificado' => $this->certificado,
            'inter.chave' => $this->chave,
            'inter.certificado_senha' => null,
            'inter.conta_corrente' => null,
            'inter.escopos' => 'boleto-cobranca.read boleto-cobranca.write',
            'inter.timeout' => 15,
            'inter.margem_token_segundos' => 60,
        ]);

        $this->app->forgetInstance(ConfiguracaoInter::class);
        Cache::flush();
        Http::preventStrayRequests();
        Mail::fake();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        @unlink($this->certificado);
        @unlink($this->chave);

        parent::tearDown();
    }

    public function test_no_dia_de_geracao_emite_o_boleto_e_envia_o_email(): void
    {
        $this->travelTo('2031-06-05 15:00:00');
        $cliente = Cliente::factory()->comPagador()->create(['nome' => 'Padaria Sol']);
        Assinatura::factory()->create([
            'cliente_id' => $cliente->id,
            'descricao' => 'Mensalidade',
            'valor' => 150,
            'dia_vencimento' => 10,
            'dia_geracao' => 5,
            'data_inicio' => '2031-01-10',
        ]);

        Http::fake([
            self::BASE.'/oauth/v2/token' => Http::response(['access_token' => 'token-teste', 'expires_in' => 3600]),
            self::BASE.'/cobranca/v3/cobrancas/'.self::CODIGO.'/pdf' => Http::response(['pdf' => base64_encode('%PDF-1.4')]),
            self::BASE.'/cobranca/v3/cobrancas/'.self::CODIGO => Http::response([
                'cobranca' => ['situacao' => 'A_RECEBER'],
                'boleto' => ['linhaDigitavel' => '34191', 'nossoNumero' => '17'],
                'pix' => ['pixCopiaECola' => '000201'],
            ]),
            self::BASE.'/cobranca/v3/cobrancas' => Http::response(['codigoSolicitacao' => self::CODIGO]),
        ]);

        $this->artisan('cobrancas:gerar')
            ->expectsOutputToContain('Na fila: 1')
            ->assertOk();

        $this->artisan('cobrancas:processar-fila')
            ->expectsOutputToContain('Emitidas: 1')
            ->expectsOutputToContain('E-mails enviados: 1')
            ->assertOk();

        $lancamento = Lancamento::query()->sole();
        $this->assertSame(self::CODIGO, $lancamento->codigo_solicitacao);
        $this->assertSame('34191', $lancamento->linha_digitavel);
        $this->assertSame('000201', $lancamento->pix_copia_cola);
        $this->assertNotNull($lancamento->email_enviado_em);
        $this->assertNull($lancamento->erro_emissao);
        Storage::disk('local')->assertExists('boletos/'.$lancamento->id.'.pdf');

        Http::assertSent(function (Request $request) use ($lancamento): bool {
            if ($request->method() !== 'POST' || ! str_ends_with($request->url(), '/cobranca/v3/cobrancas')) {
                return false;
            }

            return $request->data()['seuNumero'] === 'L'.str_pad((string) $lancamento->id, 14, '0', STR_PAD_LEFT)
                && $request->data()['dataVencimento'] === '2031-06-10'
                && $request->data()['numDiasAgenda'] === 30
                && $request->data()['pagador']['cpfCnpj'] === '12345678901';
        });

        Mail::assertSent(CobrancaEmitida::class, function (CobrancaEmitida $mail) use ($cliente): bool {
            return $mail->hasTo($cliente->email)
                && $mail->assunto === 'Cobrança: Mensalidade'
                && str_contains($mail->texto, 'Padaria Sol')
                && str_contains($mail->texto, 'R$ 150,00')
                && str_contains($mail->texto, '10/06/2031')
                && str_contains($mail->texto, '34191')
                && str_contains($mail->texto, '000201');
        });

        $this->artisan('cobrancas:gerar')->assertOk();
        $this->artisan('cobrancas:processar-fila')->assertOk();
        Mail::assertSentCount(1);
        $this->assertSame(1, $this->postsDeEmissao());
    }

    public function test_envia_para_todos_os_emails_do_cliente_e_a_copia_oculta(): void
    {
        $this->travelTo('2031-06-05 15:00:00');
        ConfiguracaoCobranca::atual()->update(['email_copia' => 'conferencia@empresa.com.br']);
        $cliente = Cliente::factory()->comPagador()->create([
            'email' => 'financeiro@paoquente.com.br',
            'emails_adicionais' => "contato@paoquente.com.br\noutro@paoquente.com.br",
        ]);
        Assinatura::factory()->create([
            'cliente_id' => $cliente->id,
            'descricao' => 'Mensalidade',
            'valor' => 150,
            'dia_vencimento' => 10,
            'dia_geracao' => 5,
            'data_inicio' => '2031-01-10',
        ]);
        $this->fingirBoletoPronto();

        $this->artisan('cobrancas:gerar')->assertOk();
        $this->artisan('cobrancas:processar-fila')->assertOk();

        Mail::assertSent(CobrancaEmitida::class, function (CobrancaEmitida $mail): bool {
            return $mail->hasTo('financeiro@paoquente.com.br')
                && $mail->hasTo('contato@paoquente.com.br')
                && $mail->hasTo('outro@paoquente.com.br')
                && $mail->hasBcc('conferencia@empresa.com.br');
        });
    }

    public function test_nao_repete_a_copia_oculta_quando_ela_ja_e_destinataria(): void
    {
        $this->travelTo('2031-06-05 15:00:00');
        ConfiguracaoCobranca::atual()->update(['email_copia' => 'financeiro@paoquente.com.br']);
        $cliente = Cliente::factory()->comPagador()->create([
            'email' => 'financeiro@paoquente.com.br',
        ]);
        Assinatura::factory()->create([
            'cliente_id' => $cliente->id,
            'dia_vencimento' => 10,
            'dia_geracao' => 5,
            'data_inicio' => '2031-01-10',
        ]);
        $this->fingirBoletoPronto();

        $this->artisan('cobrancas:gerar')->assertOk();
        $this->artisan('cobrancas:processar-fila')->assertOk();

        Mail::assertSent(CobrancaEmitida::class, function (CobrancaEmitida $mail): bool {
            return $mail->hasTo('financeiro@paoquente.com.br')
                && ! $mail->hasBcc('financeiro@paoquente.com.br');
        });
    }

    public function test_sem_dados_do_pagador_grava_o_erro_e_nao_chama_o_banco(): void
    {
        $this->travelTo('2031-06-05 15:00:00');
        Assinatura::factory()->create([
            'dia_vencimento' => 10,
            'dia_geracao' => 5,
            'data_inicio' => '2031-01-10',
            'valor' => 150,
        ]);

        $this->artisan('cobrancas:gerar')
            ->expectsOutputToContain('Na fila: 1')
            ->assertOk();
        $this->artisan('cobrancas:processar-fila')
            ->expectsOutputToContain('Falhas: 1')
            ->assertOk();

        $lancamento = Lancamento::query()->sole();
        $this->assertNull($lancamento->codigo_solicitacao);
        $this->assertStringContainsString('CPF ou CNPJ', (string) $lancamento->erro_emissao);
        Mail::assertNothingSent();
        $this->assertSame(0, $this->postsDeEmissao());
    }

    public function test_falha_avisa_o_email_configurado_uma_unica_vez(): void
    {
        $this->travelTo('2031-06-05 15:00:00');
        ConfiguracaoCobranca::atual()->update(['email_falha' => 'operador@exemplo.com']);
        $cliente = Cliente::factory()->create(['nome' => 'Padaria Sol']);
        Assinatura::factory()->create([
            'cliente_id' => $cliente->id,
            'descricao' => 'Servidor Mensal',
            'dia_vencimento' => 10,
            'dia_geracao' => 5,
            'data_inicio' => '2031-01-10',
            'valor' => 700,
        ]);

        $this->artisan('cobrancas:gerar')->assertOk();
        $this->artisan('cobrancas:processar-fila')->assertOk();

        $lancamento = Lancamento::query()->sole();
        $this->assertNotNull($lancamento->falha_notificada_em);
        Mail::assertSent(FalhaCobranca::class, function (FalhaCobranca $mail): bool {
            return $mail->hasTo('operador@exemplo.com')
                && $mail->assunto === 'Falha na cobrança: Servidor Mensal'
                && str_contains($mail->texto, 'Padaria Sol')
                && str_contains($mail->texto, 'R$ 700,00')
                && str_contains($mail->texto, 'CPF ou CNPJ');
        });

        $this->artisan('cobrancas:gerar')->assertOk();
        $this->artisan('cobrancas:processar-fila')->assertOk();
        Mail::assertSentCount(1);
    }

    public function test_cobranca_ja_emitida_recebe_o_email_quando_o_boleto_fica_pronto(): void
    {
        $this->travelTo('2031-06-06 15:00:00');
        $cliente = Cliente::factory()->comPagador()->create();
        $assinatura = Assinatura::factory()->create([
            'cliente_id' => $cliente->id,
            'dia_geracao' => 5,
            'dia_vencimento' => 10,
            'descricao' => 'Mensalidade',
            'valor' => 150,
        ]);
        Lancamento::factory()->create([
            'assinatura_id' => $assinatura->id,
            'competencia' => '2031-06-01',
            'vencimento' => '2031-06-10',
            'valor' => 150,
            'codigo_solicitacao' => self::CODIGO,
        ]);

        Http::fake([
            self::BASE.'/oauth/v2/token' => Http::response(['access_token' => 'token-teste', 'expires_in' => 3600]),
            self::BASE.'/cobranca/v3/cobrancas/'.self::CODIGO.'/pdf' => Http::response(['pdf' => base64_encode('%PDF-1.4')]),
            self::BASE.'/cobranca/v3/cobrancas/'.self::CODIGO => Http::response([
                'cobranca' => ['situacao' => 'A_RECEBER'],
                'boleto' => ['linhaDigitavel' => '34191', 'nossoNumero' => '17'],
                'pix' => ['pixCopiaECola' => '000201'],
            ]),
        ]);

        $this->artisan('cobrancas:gerar')
            ->expectsOutputToContain('Na fila: 1')
            ->assertOk();
        $this->artisan('cobrancas:processar-fila')
            ->expectsOutputToContain('Emitidas: 0')
            ->expectsOutputToContain('E-mails enviados: 1')
            ->assertOk();

        Mail::assertSent(CobrancaEmitida::class);
        $this->assertSame(0, $this->postsDeEmissao());
    }

    public function test_comando_roda_todo_dia_a_partir_das_oito_em_brasilia(): void
    {
        $evento = collect(app(Schedule::class)->events())
            ->first(fn ($evento) => str_contains((string) $evento->command, 'cobrancas:gerar --automatica'));

        $this->assertNotNull($evento);
        $this->assertSame('* 8-23 * * *', $evento->expression);
        $this->assertSame('America/Sao_Paulo', $evento->timezone);

        $this->travelTo('2031-06-05 10:59:00');
        $this->assertFalse($evento->isDue(app()));

        $this->travelTo('2031-06-05 11:17:00');
        $this->assertTrue($evento->isDue(app()));
        $this->assertTrue($evento->filtersPass(app()));

        ConfiguracaoCobranca::atual()->update(['ultima_geracao_automatica' => '2031-06-05']);
        $this->assertFalse($evento->filtersPass(app()));

        $fila = collect(app(Schedule::class)->events())
            ->first(fn ($evento) => str_contains((string) $evento->command, 'cobrancas:processar-fila --continuo'));

        $this->assertNotNull($fila);
        $this->assertSame('* * * * *', $fila->expression);
        $this->assertSame('America/Sao_Paulo', $fila->timezone);
    }

    public function test_geracao_automatica_roda_uma_vez_no_dia_e_recupera_dia_perdido(): void
    {
        ConfiguracaoCobranca::atual()->update(['ultima_geracao_automatica' => '2031-06-04']);
        $cliente = Cliente::factory()->comPagador()->create();
        Assinatura::factory()->create([
            'cliente_id' => $cliente->id,
            'dia_vencimento' => 10,
            'dia_geracao' => 5,
            'data_inicio' => '2031-01-10',
            'valor' => 150,
        ]);

        $this->travelTo('2031-06-06 11:17:00');

        $this->artisan('cobrancas:gerar --automatica')
            ->expectsOutputToContain('Na fila: 1')
            ->assertOk();

        $this->assertSame('2031-06-06', ConfiguracaoCobranca::atual()->ultima_geracao_automatica?->toDateString());
        $this->assertSame(1, Lancamento::query()->count());

        $this->travel(15)->minutes();

        $this->artisan('cobrancas:gerar --automatica')
            ->expectsOutputToContain('Rotina diária já executada hoje.')
            ->assertOk();
    }

    public function test_lote_emite_ate_cinco_cobrancas_por_interacao(): void
    {
        $this->travelTo('2031-06-05 15:00:00');
        Cliente::factory()->comPagador()->count(7)->create()->each(function (Cliente $cliente): void {
            Assinatura::factory()->create([
                'cliente_id' => $cliente->id,
                'dia_vencimento' => 10,
                'dia_geracao' => 5,
                'data_inicio' => '2031-01-10',
                'valor' => 150,
            ]);
        });
        $indice = 0;
        Http::fake(function (Request $request) use (&$indice) {
            if (str_ends_with($request->url(), '/oauth/v2/token')) {
                return Http::response(['access_token' => 'token-teste', 'expires_in' => 3600]);
            }

            if ($request->method() === 'POST' && str_ends_with($request->url(), '/cobranca/v3/cobrancas')) {
                $indice++;

                return Http::response(['codigoSolicitacao' => sprintf('497f6eca-6276-4993-bfeb-53cbbbba6f%02d', $indice)]);
            }

            if (str_ends_with($request->url(), '/pdf')) {
                return Http::response(['pdf' => base64_encode('%PDF-1.4')]);
            }

            return Http::response([
                'cobranca' => ['situacao' => 'A_RECEBER'],
                'boleto' => ['linhaDigitavel' => '34191', 'nossoNumero' => '17'],
                'pix' => ['pixCopiaECola' => '000201'],
            ]);
        });

        $this->artisan('cobrancas:gerar')
            ->expectsOutputToContain('Na fila: 7')
            ->assertOk();

        $this->artisan('cobrancas:processar-fila')
            ->expectsOutputToContain('Emitidas: 5')
            ->expectsOutputToContain('E-mails enviados: 5')
            ->assertOk();
        $this->assertSame(5, $this->postsDeEmissao());
        Mail::assertSentCount(5);

        $this->artisan('cobrancas:processar-fila')
            ->expectsOutputToContain('Emitidas: 2')
            ->expectsOutputToContain('E-mails enviados: 2')
            ->assertOk();
        $this->assertSame(7, $this->postsDeEmissao());
        Mail::assertSentCount(7);
    }

    public function test_boleto_em_processamento_nao_segura_a_proxima_emissao(): void
    {
        $this->travelTo('2031-06-05 15:01:00');
        Cliente::factory()->comPagador()->count(6)->create()->each(function (Cliente $cliente): void {
            Assinatura::factory()->create([
                'cliente_id' => $cliente->id,
                'dia_vencimento' => 10,
                'dia_geracao' => 5,
                'data_inicio' => '2031-01-10',
                'valor' => 150,
            ]);
        });
        $posts = 0;
        Http::fake(function (Request $request) use (&$posts) {
            if (str_ends_with($request->url(), '/oauth/v2/token')) {
                return Http::response(['access_token' => 'token-teste', 'expires_in' => 3600]);
            }

            if ($request->method() === 'POST' && str_ends_with($request->url(), '/cobranca/v3/cobrancas')) {
                $posts++;

                return Http::response(['codigoSolicitacao' => sprintf('11111111-1111-1111-1111-1111111111%02d', $posts)]);
            }

            if (str_ends_with($request->url(), '/pdf')) {
                return Http::response(['pdf' => base64_encode('%PDF-1.4')]);
            }

            return Http::response([
                'cobranca' => ['situacao' => 'EM_PROCESSAMENTO'],
            ]);
        });

        $this->artisan('cobrancas:gerar')->assertOk();
        $this->artisan('cobrancas:processar-fila')
            ->expectsOutputToContain('Emitidas: 5')
            ->expectsOutputToContain('Aguardando o boleto: 5')
            ->assertOk();

        $this->assertSame(5, $this->postsDeEmissao());
        Mail::assertNothingSent();

        $this->travel(1)->minutes();
        $this->artisan('cobrancas:processar-fila')
            ->expectsOutputToContain('Emitidas: 1')
            ->expectsOutputToContain('Aguardando o boleto: 6')
            ->assertOk();

        $this->assertSame(6, $this->postsDeEmissao());
        $this->assertSame(6, Lancamento::query()->whereNotNull('codigo_solicitacao')->count());
        Mail::assertNothingSent();
    }

    public function test_boleto_pronto_fura_a_fila_das_cobrancas_ja_solicitadas(): void
    {
        $this->travelTo('2031-06-05 15:01:00');
        $cliente = Cliente::factory()->comPagador()->create();

        for ($indice = 1; $indice <= 5; $indice++) {
            $assinatura = Assinatura::factory()->create([
                'cliente_id' => $cliente->id,
                'dia_vencimento' => 10,
                'dia_geracao' => 5,
                'data_inicio' => '2031-01-10',
                'valor' => 100 + $indice,
            ]);
            $aguardando = Lancamento::factory()->create([
                'assinatura_id' => $assinatura->id,
                'competencia' => '2031-06-01',
                'vencimento' => '2031-06-10',
                'valor' => 100 + $indice,
                'codigo_solicitacao' => sprintf('33333333-3333-3333-3333-3333333333%02d', $indice),
            ]);
            FilaEmissao::query()->create([
                'lancamento_id' => $aguardando->id,
                'disponivel_em' => now(),
                'prioridade' => false,
            ]);
        }

        $assinaturaPrioritaria = Assinatura::factory()->create([
            'cliente_id' => $cliente->id,
            'dia_vencimento' => 10,
            'dia_geracao' => 5,
            'data_inicio' => '2031-01-10',
            'valor' => 150,
        ]);
        $pronto = Lancamento::factory()->create([
            'assinatura_id' => $assinaturaPrioritaria->id,
            'competencia' => '2031-06-01',
            'vencimento' => '2031-06-10',
            'valor' => 150,
            'codigo_solicitacao' => self::CODIGO,
        ]);
        FilaEmissao::query()->create([
            'lancamento_id' => $pronto->id,
            'disponivel_em' => now(),
            'prioridade' => true,
        ]);

        Http::fake(function (Request $request) {
            if (str_ends_with($request->url(), '/oauth/v2/token')) {
                return Http::response(['access_token' => 'token-teste', 'expires_in' => 3600]);
            }

            if (str_contains($request->url(), self::CODIGO.'/pdf')) {
                return Http::response(['pdf' => base64_encode('%PDF-1.4')]);
            }

            if (str_ends_with($request->url(), self::CODIGO)) {
                return Http::response([
                    'cobranca' => ['situacao' => 'A_RECEBER'],
                    'boleto' => ['linhaDigitavel' => '34191', 'nossoNumero' => '17'],
                    'pix' => ['pixCopiaECola' => '000201'],
                ]);
            }

            return Http::response([
                'cobranca' => ['situacao' => 'EM_PROCESSAMENTO'],
            ]);
        });

        $this->artisan('cobrancas:processar-fila')
            ->expectsOutputToContain('E-mails enviados: 1')
            ->assertOk();

        $this->assertNotNull($pronto->fresh()->email_enviado_em);
    }

    public function test_proxima_interacao_recupera_pdfs_do_lote_anterior_e_ja_pede_novo_lote_de_cinco(): void
    {
        $this->travelTo('2031-06-05 11:03:00');
        Cliente::factory()->comPagador()->count(8)->create()->each(function (Cliente $cliente): void {
            Assinatura::factory()->create([
                'cliente_id' => $cliente->id,
                'dia_vencimento' => 10,
                'dia_geracao' => 5,
                'data_inicio' => '2031-01-10',
                'valor' => 150,
            ]);
        });

        $sequencia = 0;
        $consultasPorCodigo = [];

        Http::fake(function (Request $request) use (&$sequencia, &$consultasPorCodigo) {
            if (str_ends_with($request->url(), '/oauth/v2/token')) {
                return Http::response(['access_token' => 'token-teste', 'expires_in' => 3600]);
            }

            if ($request->method() === 'POST' && str_ends_with($request->url(), '/cobranca/v3/cobrancas')) {
                $sequencia++;

                return Http::response([
                    'codigoSolicitacao' => sprintf('44444444-4444-4444-4444-4444444444%02d', $sequencia),
                ]);
            }

            if (str_ends_with($request->url(), '/pdf')) {
                return Http::response(['pdf' => base64_encode('%PDF-1.4')]);
            }

            $partes = explode('/', $request->url());
            $codigo = end($partes);
            $consultasPorCodigo[$codigo] = ($consultasPorCodigo[$codigo] ?? 0) + 1;

            if ($consultasPorCodigo[$codigo] === 1) {
                return Http::response([
                    'cobranca' => ['situacao' => 'EM_PROCESSAMENTO'],
                ]);
            }

            return Http::response([
                'cobranca' => ['situacao' => 'A_RECEBER'],
                'boleto' => ['linhaDigitavel' => '34191', 'nossoNumero' => '17'],
                'pix' => ['pixCopiaECola' => '000201'],
            ]);
        });

        $this->artisan('cobrancas:gerar --automatica')
            ->expectsOutputToContain('Na fila: 8')
            ->assertOk();

        $this->artisan('cobrancas:processar-fila')
            ->expectsOutputToContain('Emitidas: 5')
            ->expectsOutputToContain('E-mails enviados: 0')
            ->expectsOutputToContain('Aguardando o boleto: 5')
            ->assertOk();

        $this->assertSame(5, $this->postsDeEmissao());
        Mail::assertNothingSent();

        $this->travel(5)->minutes();

        $this->artisan('cobrancas:processar-fila')
            ->expectsOutputToContain('Emitidas: 3')
            ->expectsOutputToContain('E-mails enviados: 5')
            ->expectsOutputToContain('Aguardando o boleto: 3')
            ->assertOk();

        $this->assertSame(8, $this->postsDeEmissao());
        Mail::assertSentCount(5);

        $this->travel(5)->minutes();

        $this->artisan('cobrancas:processar-fila')
            ->expectsOutputToContain('Emitidas: 0')
            ->expectsOutputToContain('E-mails enviados: 3')
            ->expectsOutputToContain('Aguardando o boleto: 0')
            ->assertOk();

        Mail::assertSentCount(8);

        $this->artisan('cobrancas:processar-fila')
            ->expectsOutputToContain('Fila vazia.')
            ->assertOk();
    }

    public function test_modo_continuo_processa_varias_ondas_de_cinco_e_envia_emails_na_mesma_execucao(): void
    {
        $this->travelTo('2031-06-05 11:03:00');
        Cliente::factory()->comPagador()->count(12)->create()->each(function (Cliente $cliente): void {
            Assinatura::factory()->create([
                'cliente_id' => $cliente->id,
                'dia_vencimento' => 10,
                'dia_geracao' => 5,
                'data_inicio' => '2031-01-10',
                'valor' => 150,
            ]);
        });

        $sequencia = 0;
        $consultasPorCodigo = [];

        Http::fake(function (Request $request) use (&$sequencia, &$consultasPorCodigo) {
            if (str_ends_with($request->url(), '/oauth/v2/token')) {
                return Http::response(['access_token' => 'token-teste', 'expires_in' => 3600]);
            }

            if ($request->method() === 'POST' && str_ends_with($request->url(), '/cobranca/v3/cobrancas')) {
                $sequencia++;

                return Http::response([
                    'codigoSolicitacao' => sprintf('55555555-5555-5555-5555-5555555555%02d', $sequencia),
                ]);
            }

            if (str_ends_with($request->url(), '/pdf')) {
                return Http::response(['pdf' => base64_encode('%PDF-1.4')]);
            }

            $partes = explode('/', $request->url());
            $codigo = end($partes);
            $consultasPorCodigo[$codigo] = ($consultasPorCodigo[$codigo] ?? 0) + 1;

            if ($consultasPorCodigo[$codigo] === 1) {
                return Http::response([
                    'cobranca' => ['situacao' => 'EM_PROCESSAMENTO'],
                ]);
            }

            return Http::response([
                'cobranca' => ['situacao' => 'A_RECEBER'],
                'boleto' => ['linhaDigitavel' => '34191', 'nossoNumero' => '17'],
                'pix' => ['pixCopiaECola' => '000201'],
            ]);
        });

        $this->artisan('cobrancas:gerar --automatica')->assertOk();

        $this->artisan('cobrancas:processar-fila --continuo')
            ->expectsOutputToContain('Emitidas: 12')
            ->expectsOutputToContain('E-mails enviados: 12')
            ->expectsOutputToContain('Aguardando o boleto: 0')
            ->assertOk();

        $this->assertSame(12, $this->postsDeEmissao());
        Mail::assertSentCount(12);
    }

    public function test_erro_500_na_emissao_reagenda_na_fila_e_conclui_quando_o_banco_volta(): void
    {
        $this->travelTo('2031-06-05 11:03:00');
        $cliente = Cliente::factory()->comPagador()->create(['email' => 'cliente@exemplo.com.br']);
        Assinatura::factory()->create([
            'cliente_id' => $cliente->id,
            'dia_vencimento' => 10,
            'dia_geracao' => 5,
            'data_inicio' => '2031-01-10',
            'valor' => 150,
        ]);

        $tentativasPost = 0;

        Http::fake(function (Request $request) use (&$tentativasPost) {
            if (str_ends_with($request->url(), '/oauth/v2/token')) {
                return Http::response(['access_token' => 'token-teste', 'expires_in' => 3600]);
            }

            if ($request->method() === 'POST' && str_ends_with($request->url(), '/cobranca/v3/cobrancas')) {
                $tentativasPost++;

                if ($tentativasPost === 1) {
                    return Http::response(['title' => 'Erro interno'], 500);
                }

                return Http::response(['codigoSolicitacao' => self::CODIGO]);
            }

            if (str_ends_with($request->url(), '/pdf')) {
                return Http::response(['pdf' => base64_encode('%PDF-1.4')]);
            }

            return Http::response([
                'cobranca' => ['situacao' => 'A_RECEBER'],
                'boleto' => ['linhaDigitavel' => '34191', 'nossoNumero' => '17'],
                'pix' => ['pixCopiaECola' => '000201'],
            ]);
        });

        $this->artisan('cobrancas:gerar')->assertOk();

        $this->artisan('cobrancas:processar-fila')
            ->expectsOutputToContain('Aguardando o boleto: 1')
            ->expectsOutputToContain('Falhas: 0')
            ->assertOk();

        $fila = FilaEmissao::query()->sole();
        $this->assertNull($fila->processado_em);
        $this->assertStringContainsString('500', (string) Lancamento::query()->sole()->erro_emissao);
        Mail::assertNothingSent();

        $this->travel(5)->minutes();

        $this->artisan('cobrancas:processar-fila')
            ->expectsOutputToContain('Emitidas: 1')
            ->expectsOutputToContain('E-mails enviados: 1')
            ->assertOk();

        $lancamento = Lancamento::query()->sole();
        $this->assertSame(self::CODIGO, $lancamento->codigo_solicitacao);
        $this->assertNull($lancamento->erro_emissao);
        $this->assertNotNull($lancamento->email_enviado_em);
        $this->assertNotNull($fila->fresh()->processado_em);
        Mail::assertSentCount(1);
    }

    public function test_reenfileirar_item_antigo_reseta_created_at_da_janela_de_seis_horas(): void
    {
        $this->travelTo('2031-06-05 18:00:00');
        $cliente = Cliente::factory()->comPagador()->create();
        $assinatura = Assinatura::factory()->create([
            'cliente_id' => $cliente->id,
            'dia_vencimento' => 10,
            'dia_geracao' => 5,
            'data_inicio' => '2031-01-10',
        ]);
        $lancamento = Lancamento::factory()->create([
            'assinatura_id' => $assinatura->id,
            'competencia' => '2031-06-01',
            'vencimento' => '2031-06-10',
            'codigo_solicitacao' => self::CODIGO,
            'erro_emissao' => 'O boleto continuou em processamento no Banco Inter.',
        ]);
        $fila = new FilaEmissao;
        $fila->forceFill([
            'lancamento_id' => $lancamento->id,
            'disponivel_em' => now()->subHours(7),
            'processado_em' => now()->subHour(),
            'created_at' => now()->subHours(7),
        ])->save();

        Http::fake([
            self::BASE.'/oauth/v2/token' => Http::response(['access_token' => 'token-teste', 'expires_in' => 3600]),
            self::BASE.'/cobranca/v3/cobrancas/'.self::CODIGO => Http::response([
                'cobranca' => ['situacao' => 'EM_PROCESSAMENTO'],
            ]),
        ]);

        $this->artisan('cobrancas:gerar')
            ->expectsOutputToContain('Na fila: 1')
            ->assertOk();

        $this->artisan('cobrancas:processar-fila')
            ->expectsOutputToContain('Aguardando o boleto: 1')
            ->expectsOutputToContain('Falhas: 0')
            ->assertOk();

        $fila->refresh();
        $this->assertNull($fila->processado_em);
        $this->assertTrue($fila->created_at->greaterThan(now()->subMinute()));
        $this->assertNull($lancamento->fresh()->erro_emissao);
    }

    private function fingirBoletoPronto(): void
    {
        Http::fake([
            self::BASE.'/oauth/v2/token' => Http::response(['access_token' => 'token-teste', 'expires_in' => 3600]),
            self::BASE.'/cobranca/v3/cobrancas/'.self::CODIGO.'/pdf' => Http::response(['pdf' => base64_encode('%PDF-1.4')]),
            self::BASE.'/cobranca/v3/cobrancas/'.self::CODIGO => Http::response([
                'cobranca' => ['situacao' => 'A_RECEBER'],
                'boleto' => ['linhaDigitavel' => '34191', 'nossoNumero' => '17'],
                'pix' => ['pixCopiaECola' => '000201'],
            ]),
            self::BASE.'/cobranca/v3/cobrancas' => Http::response(['codigoSolicitacao' => self::CODIGO]),
        ]);
    }

    private function postsDeEmissao(): int
    {
        return collect(Http::recorded())
            ->filter(fn (array $par) => $par[0]->method() === 'POST' && str_ends_with($par[0]->url(), '/cobranca/v3/cobrancas'))
            ->count();
    }
}
