<?php

namespace App\Repositories\Contracts;

use App\DTO\Cobrancas\FiltroListagemCobranca;
use App\DTO\Cobrancas\ResumoListagemCobranca;
use App\Models\Lancamento;
use App\Repositories\PaginationPresenter;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

interface LancamentoRepositoryInterface
{
    /**
     * Há um lançamento desta assinatura na competência informada (Y-m-d).
     */
    public function existe(int $assinaturaId, string $competencia): bool;

    /**
     * Competência mais recente da assinatura, ou null se ainda não houver lançamentos.
     */
    public function ultimaCompetencia(int $assinaturaId): ?string;

    /**
     * Cria um lançamento em aberto, com o valor informado naquele momento.
     */
    public function criar(int $assinaturaId, string $competencia, string $valor, string $vencimento): Lancamento;

    /**
     * Cria uma cobrança avulsa, sem assinatura, já com o vencimento informado.
     */
    public function criarAvulsa(int $clienteId, string $descricao, string $valor, string $vencimento): Lancamento;

    /**
     * Cobranças avulsas do cliente, da mais recente para a mais antiga.
     *
     * @return Collection<int, Lancamento>
     */
    public function listarAvulsas(int $clienteId): Collection;

    /**
     * Cobrança avulsa deste cliente, ou null se o id não pertencer a ele.
     */
    public function buscarAvulsaDoCliente(int $clienteId, int $lancamentoId): ?Lancamento;

    /**
     * Lançamento desta assinatura, ou null se o id não pertencer a ela.
     */
    public function buscarDaAssinatura(int $assinaturaId, int $lancamentoId): ?Lancamento;

    /**
     * A assinatura tem ao menos um lançamento pago.
     */
    public function temPagos(int $assinaturaId): bool;

    /**
     * Marca o lançamento como pago no instante informado (UTC).
     */
    public function marcarPago(Lancamento $lancamento, CarbonInterface $pagoEm): void;

    /**
     * Cancela o lançamento.
     */
    public function cancelar(Lancamento $lancamento): void;

    /**
     * Corrige valor e vencimento de um lançamento em aberto.
     */
    public function atualizar(Lancamento $lancamento, string $valor, string $vencimento): void;

    /**
     * Cancela lançamentos em aberto com vencimento depois de $dataFim (Y-m-d).
     */
    public function cancelarAbertosComVencimentoApos(int $assinaturaId, string $dataFim): void;

    /**
     * Lançamento da competência (Y-m-d), ou null se ainda não existir.
     */
    public function buscarPorCompetencia(int $assinaturaId, string $competencia): ?Lancamento;

    /**
     * Lançamento pelo identificador devolvido pelo Banco Inter, ou null.
     */
    public function buscarPorCodigoSolicitacao(string $codigoSolicitacao): ?Lancamento;

    /**
     * Lançamento pelo id local, ou null.
     */
    public function buscarPorId(int $id): ?Lancamento;

    /**
     * Cobranças em aberto já emitidas no banco e ainda sem e-mail.
     *
     * @return Collection<int, Lancamento>
     */
    public function pendentesDeEmail(): Collection;

    /**
     * Cobranças avulsas em aberto que ainda não tiveram o e-mail enviado.
     *
     * @return Collection<int, Lancamento>
     */
    public function avulsosEmAberto(): Collection;

    /**
     * Cobranças de assinatura que já tentaram emitir, falharam e continuam sem boleto.
     *
     * @return Collection<int, Lancamento>
     */
    public function assinaturasComFalhaDeEmissao(): Collection;

    /**
     * Grava o identificador devolvido na emissão e limpa o erro anterior.
     */
    public function registrarSolicitacao(Lancamento $lancamento, string $codigoSolicitacao): void;

    /**
     * Grava a linha, o Pix e o instante em que o e-mail foi enviado.
     */
    public function registrarEnvio(
        Lancamento $lancamento,
        string $linhaDigitavel,
        ?string $pixCopiaCola,
        ?string $nossoNumero,
        CarbonInterface $enviadoEm,
    ): void;

    /**
     * Guarda o motivo pelo qual a emissão ou o e-mail não concluíram. Null limpa o erro.
     */
    public function registrarFalha(Lancamento $lancamento, ?string $erro): void;

    /**
     * Marca que o aviso desta falha já foi enviado ao responsável.
     */
    public function registrarAvisoDeFalha(Lancamento $lancamento, CarbonInterface $quando): void;

    /**
     * Cobranças com vencimento no período, de assinatura ou avulsas.
     */
    public function paginarPorPeriodo(FiltroListagemCobranca $filtro, int $pagina, int $porPagina): PaginationPresenter;

    /**
     * Quantidade e valores do período, para conferir emissão e baixa.
     */
    public function resumirPorPeriodo(FiltroListagemCobranca $filtro): ResumoListagemCobranca;
}
