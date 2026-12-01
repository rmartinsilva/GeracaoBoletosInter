<?php

namespace App\Http\Controllers\Painel;

use App\DTO\Assinaturas\CreateAssinaturaDTO;
use App\DTO\Assinaturas\UpdateAssinaturaDTO;
use App\Enums\Periodicidade;
use App\Enums\SituacaoAssinatura;
use App\Enums\SituacaoCliente;
use App\Exceptions\RegraNegocioException;
use App\Http\Requests\Painel\AtualizarLancamentoRequest;
use App\Http\Requests\Painel\RegistrarPagamentoRequest;
use App\Http\Requests\Painel\StoreAssinaturaRequest;
use App\Http\Requests\Painel\UpdateAssinaturaRequest;
use App\Services\AssinaturaService;
use App\Services\ClienteService;
use App\Services\Inter\ExcecaoInter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use stdClass;

class AssinaturaController extends PainelController
{
    public function __construct(
        protected Request $request,
        protected AssinaturaService $assinaturaService,
        protected ClienteService $clienteService,
    ) {
        parent::__construct($request);
    }

    /**
     * Exibe o formulário de uma nova assinatura.
     */
    public function create(int $cliente): View|RedirectResponse
    {
        $this->checkPermissionOrFail('cliente_cadastrar');

        $clienteEdit = $this->buscarCliente($cliente);

        if (! $clienteEdit) {
            return $this->clienteAusente();
        }

        if ($this->clienteInativo($clienteEdit)) {
            return $this->clienteInativoRedireciona($cliente);
        }

        return view('painel.assinaturas.form', [
            'titulo' => 'Nova Assinatura',
            'usuario' => $this->usuario,
            'listaPermissoes' => $this->listaPermissoes,
            'cliente' => $clienteEdit,
            'assinaturaEdit' => null,
            'periodicidades' => Periodicidade::cases(),
        ]);
    }

    /**
     * Salva a assinatura e gera os lançamentos até o mês atual.
     */
    public function store(StoreAssinaturaRequest $request, int $cliente): RedirectResponse
    {
        $this->checkPermissionOrFail('cliente_cadastrar');

        $clienteEdit = $this->buscarCliente($cliente);

        if (! $clienteEdit) {
            return $this->clienteAusente();
        }

        if ($this->clienteInativo($clienteEdit)) {
            return $this->clienteInativoRedireciona($cliente);
        }

        try {
            $resultado = $this->assinaturaService->criar(CreateAssinaturaDTO::makeFromRequest($request, $cliente));

            return redirect()
                ->route('assinaturas.show', [$cliente, $resultado['assinatura']->id])
                ->with('success', $this->mensagemCadastro($resultado['gerados'], $resultado['limitado']));
        } catch (RegraNegocioException $e) {
            return redirect()->back()
                ->withInput()
                ->withErrors(['error' => $e->getMessage()]);
        } catch (\Exception $e) {
            report($e);

            return redirect()->back()
                ->withInput()
                ->withErrors(['error' => 'Erro ao cadastrar assinatura: '.$e->getMessage()]);
        }
    }

    /**
     * Histórico de lançamentos da assinatura.
     */
    public function show(int $cliente, int $assinatura): View|RedirectResponse
    {
        $this->checkPermissionOrFail('cliente_visualizar');

        if (! $this->buscarCliente($cliente)) {
            return $this->clienteAusente();
        }

        $assinaturaEdit = $this->assinaturaService->buscarParaExibicao($cliente, $assinatura);

        if (! $assinaturaEdit) {
            return $this->assinaturaAusente($cliente);
        }

        return view('painel.assinaturas.show', [
            'titulo' => $assinaturaEdit->descricao,
            'usuario' => $this->usuario,
            'listaPermissoes' => $this->listaPermissoes,
            'assinatura' => $assinaturaEdit,
        ]);
    }

    /**
     * Exibe o formulário de edição da assinatura.
     */
    public function edit(int $cliente, int $assinatura): View|RedirectResponse
    {
        $this->checkPermissionOrFail('cliente_editar');

        $clienteEdit = $this->buscarCliente($cliente);

        if (! $clienteEdit) {
            return $this->clienteAusente();
        }

        $assinaturaEdit = $this->assinaturaDoCliente($cliente, $assinatura);

        if (! $assinaturaEdit) {
            return $this->assinaturaAusente($cliente);
        }

        return view('painel.assinaturas.form', [
            'titulo' => 'Editar Assinatura',
            'usuario' => $this->usuario,
            'listaPermissoes' => $this->listaPermissoes,
            'cliente' => $clienteEdit,
            'assinaturaEdit' => $assinaturaEdit,
            'periodicidades' => Periodicidade::cases(),
            'situacoes' => SituacaoAssinatura::cases(),
        ]);
    }

    /**
     * Atualiza a assinatura. O histórico de lançamentos já gerados é mantido.
     */
    public function update(UpdateAssinaturaRequest $request, int $cliente, int $assinatura): RedirectResponse
    {
        $this->checkPermissionOrFail('cliente_editar');

        if (! $this->buscarCliente($cliente)) {
            return $this->clienteAusente();
        }

        if (! $this->assinaturaDoCliente($cliente, $assinatura)) {
            return $this->assinaturaAusente($cliente);
        }

        try {
            $atualizada = $this->assinaturaService->atualizar(UpdateAssinaturaDTO::makeFromRequest($request, $assinatura));

            if (! $atualizada) {
                return $this->assinaturaAusente($cliente);
            }

            return redirect()
                ->route('assinaturas.show', [$cliente, $assinatura])
                ->with('success', 'Assinatura atualizada com sucesso!');
        } catch (RegraNegocioException $e) {
            return redirect()->back()
                ->withInput()
                ->withErrors(['error' => $e->getMessage()]);
        } catch (\Exception $e) {
            report($e);

            return redirect()->back()
                ->withInput()
                ->withErrors(['error' => 'Erro ao atualizar assinatura: '.$e->getMessage()]);
        }
    }

    /**
     * Exclui a assinatura quando ainda não há pagamento registrado.
     */
    public function destroy(int $cliente, int $assinatura): RedirectResponse
    {
        $this->checkPermissionOrFail('cliente_deletar');

        if (! $this->buscarCliente($cliente)) {
            return $this->clienteAusente();
        }

        if (! $this->assinaturaDoCliente($cliente, $assinatura)) {
            return $this->assinaturaAusente($cliente);
        }

        try {
            if ($this->assinaturaService->deletar($assinatura)) {
                return redirect()
                    ->route('clientes.show', $cliente)
                    ->with('success', 'Assinatura excluída com sucesso!');
            }

            return $this->assinaturaAusente($cliente);
        } catch (RegraNegocioException $e) {
            return redirect()
                ->route('assinaturas.show', [$cliente, $assinatura])
                ->withErrors(['error' => $e->getMessage()]);
        } catch (\Exception $e) {
            report($e);

            return redirect()
                ->route('assinaturas.show', [$cliente, $assinatura])
                ->withErrors(['error' => 'Erro ao excluir assinatura: '.$e->getMessage()]);
        }
    }

    /**
     * Gera o lançamento do próximo período e já solicita a emissão do boleto quando elegível.
     */
    public function gerarProximo(int $cliente, int $assinatura): RedirectResponse
    {
        $this->checkPermissionOrFail('cliente_editar');

        if (! $this->assinaturaDoCliente($cliente, $assinatura)) {
            return $this->assinaturaAusente($cliente);
        }

        try {
            $lancamento = $this->assinaturaService->gerarProximo($assinatura);
            $competencia = $lancamento->competencia->format('m/Y');
            $resumo = $this->assinaturaService->emitirProximoGerado($lancamento);

            return redirect()
                ->route('assinaturas.show', [$cliente, $assinatura])
                ->with('success', $this->mensagemGeracaoProximo($competencia, $resumo));
        } catch (RegraNegocioException $e) {
            return redirect()
                ->route('assinaturas.show', [$cliente, $assinatura])
                ->withErrors(['error' => $e->getMessage()]);
        } catch (\Exception $e) {
            report($e);

            return redirect()
                ->route('assinaturas.show', [$cliente, $assinatura])
                ->withErrors(['error' => 'Erro ao gerar lançamento: '.$e->getMessage()]);
        }
    }

    /**
     * Solicita o boleto ao Banco Inter (ou conclui o envio do e-mail) para um lançamento em aberto.
     */
    public function emitirLancamento(int $cliente, int $assinatura, int $lancamento): RedirectResponse
    {
        $this->checkPermissionOrFail('cliente_editar');

        if (! $this->assinaturaDoCliente($cliente, $assinatura)) {
            return $this->assinaturaAusente($cliente);
        }

        try {
            $resumo = $this->assinaturaService->emitirLancamento($assinatura, $lancamento);

            if ($resumo['falhas'] > 0) {
                return redirect()
                    ->route('assinaturas.show', [$cliente, $assinatura])
                    ->withErrors(['error' => 'Não foi possível emitir o boleto. Confira o motivo na lista.']);
            }

            $mensagem = $resumo['enviadas'] > 0
                ? 'Boleto emitido e enviado por e-mail.'
                : 'Boleto solicitado ao Banco Inter. O e-mail será enviado assim que o PDF ficar pronto.';

            return redirect()
                ->route('assinaturas.show', [$cliente, $assinatura])
                ->with('success', $mensagem);
        } catch (RegraNegocioException|ExcecaoInter $e) {
            return redirect()
                ->route('assinaturas.show', [$cliente, $assinatura])
                ->withErrors(['error' => $e->getMessage()]);
        } catch (\Exception $e) {
            report($e);

            return redirect()
                ->route('assinaturas.show', [$cliente, $assinatura])
                ->withErrors(['error' => 'Erro ao emitir boleto: '.$e->getMessage()]);
        }
    }

    /**
     * Registra o pagamento de um lançamento em aberto.
     */
    public function registrarPagamento(RegistrarPagamentoRequest $request, int $cliente, int $assinatura, int $lancamento): RedirectResponse
    {
        $this->checkPermissionOrFail('cliente_editar');

        if (! $this->assinaturaDoCliente($cliente, $assinatura)) {
            return $this->assinaturaAusente($cliente);
        }

        try {
            $resultado = $this->assinaturaService->registrarPagamento($assinatura, $lancamento, $request->validated('data_pagamento'));

            $redirecionamento = redirect()
                ->route('assinaturas.show', [$cliente, $assinatura])
                ->with('success', $resultado['baixa_inter']
                    ? 'Pagamento registrado e boleto baixado no Banco Inter.'
                    : 'Pagamento registrado.');

            if ($resultado['aviso_inter'] !== null) {
                $redirecionamento->withErrors([
                    'error' => 'Não foi possível baixar o boleto no Banco Inter: '.$resultado['aviso_inter'],
                ]);
            }

            return $redirecionamento;
        } catch (RegraNegocioException $e) {
            return redirect()
                ->route('assinaturas.show', [$cliente, $assinatura])
                ->withErrors(['error' => $e->getMessage()]);
        } catch (\Exception $e) {
            report($e);

            return redirect()
                ->route('assinaturas.show', [$cliente, $assinatura])
                ->withErrors(['error' => 'Erro ao registrar pagamento: '.$e->getMessage()]);
        }
    }

    /**
     * Cancela um lançamento em aberto, sem apagar o histórico.
     */
    public function cancelarLancamento(int $cliente, int $assinatura, int $lancamento): RedirectResponse
    {
        $this->checkPermissionOrFail('cliente_editar');

        if (! $this->assinaturaDoCliente($cliente, $assinatura)) {
            return $this->assinaturaAusente($cliente);
        }

        try {
            $resultado = $this->assinaturaService->cancelarLancamento($assinatura, $lancamento);

            $redirecionamento = redirect()
                ->route('assinaturas.show', [$cliente, $assinatura])
                ->with('success', $resultado['baixa_inter']
                    ? 'Lançamento cancelado e boleto cancelado no Banco Inter.'
                    : 'Lançamento cancelado.');

            if ($resultado['aviso_inter'] !== null) {
                $redirecionamento->withErrors([
                    'error' => 'Não foi possível cancelar o boleto no Banco Inter: '.$resultado['aviso_inter'],
                ]);
            }

            return $redirecionamento;
        } catch (RegraNegocioException $e) {
            return redirect()
                ->route('assinaturas.show', [$cliente, $assinatura])
                ->withErrors(['error' => $e->getMessage()]);
        } catch (\Exception $e) {
            report($e);

            return redirect()
                ->route('assinaturas.show', [$cliente, $assinatura])
                ->withErrors(['error' => 'Erro ao cancelar lançamento: '.$e->getMessage()]);
        }
    }

    /**
     * Corrige valor e vencimento de um lançamento em aberto.
     */
    public function atualizarLancamento(AtualizarLancamentoRequest $request, int $cliente, int $assinatura, int $lancamento): RedirectResponse
    {
        $this->checkPermissionOrFail('cliente_editar');

        if (! $this->assinaturaDoCliente($cliente, $assinatura)) {
            return $this->assinaturaAusente($cliente);
        }

        try {
            $this->assinaturaService->atualizarLancamento(
                $assinatura,
                $lancamento,
                (string) $request->validated('valor'),
                $request->validated('vencimento'),
            );

            return redirect()
                ->route('assinaturas.show', [$cliente, $assinatura])
                ->with('success', 'Lançamento atualizado.');
        } catch (RegraNegocioException $e) {
            return redirect()
                ->route('assinaturas.show', [$cliente, $assinatura])
                ->withInput()
                ->withErrors(['error' => $e->getMessage()]);
        } catch (\Exception $e) {
            report($e);

            return redirect()
                ->route('assinaturas.show', [$cliente, $assinatura])
                ->withInput()
                ->withErrors(['error' => 'Erro ao atualizar lançamento: '.$e->getMessage()]);
        }
    }

    private function buscarCliente(int $clienteId): ?stdClass
    {
        return $this->clienteService->buscarPorId($clienteId);
    }

    /**
     * Garante que a assinatura pertence ao cliente da URL.
     */
    private function assinaturaDoCliente(int $clienteId, int $assinaturaId): ?stdClass
    {
        $assinatura = $this->assinaturaService->buscarPorId($assinaturaId);

        if (! $assinatura || (int) $assinatura->cliente_id !== $clienteId) {
            return null;
        }

        return $assinatura;
    }

    private function clienteAusente(): RedirectResponse
    {
        return redirect()
            ->route('clientes.index')
            ->withErrors(['error' => 'Cliente não encontrado.']);
    }

    private function clienteInativo(stdClass $cliente): bool
    {
        return ($cliente->situacao ?? SituacaoCliente::Ativo->value) !== SituacaoCliente::Ativo->value;
    }

    private function clienteInativoRedireciona(int $clienteId): RedirectResponse
    {
        return redirect()
            ->route('clientes.show', $clienteId)
            ->withErrors(['error' => 'Cliente inativo não recebe assinatura nova. Reative o cliente antes.']);
    }

    private function assinaturaAusente(int $clienteId): RedirectResponse
    {
        return redirect()
            ->route('clientes.show', $clienteId)
            ->withErrors(['error' => 'Assinatura não encontrada.']);
    }

    private function mensagemCadastro(int $gerados, bool $limitado): string
    {
        $texto = match ($gerados) {
            0 => 'Assinatura cadastrada com sucesso! Nenhum lançamento foi gerado.',
            1 => 'Assinatura cadastrada com sucesso! Foi gerado 1 lançamento.',
            default => "Assinatura cadastrada com sucesso! Foram gerados {$gerados} lançamentos.",
        };

        if ($limitado) {
            $texto .= ' Entraram só os 120 lançamentos mais recentes.';
        }

        return $texto;
    }

    /**
     * @param  array{emitidas: int, enviadas: int, aguardando: int, falhas: int}|null  $resumo
     */
    private function mensagemGeracaoProximo(string $competencia, ?array $resumo): string
    {
        if ($resumo === null) {
            return 'Lançamento de '.$competencia.' gerado.';
        }

        if ($resumo['enviadas'] > 0) {
            return 'Lançamento de '.$competencia.' gerado, boleto emitido e enviado por e-mail.';
        }

        if ($resumo['aguardando'] > 0) {
            return 'Lançamento de '.$competencia.' gerado e solicitado ao Banco Inter. O e-mail será enviado assim que o PDF ficar pronto.';
        }

        return 'Lançamento de '.$competencia.' gerado, mas a emissão falhou. Confira o motivo na lista.';
    }
}
