<?php
/**
 * Interpreta a requisição do visitante para o shortcode `[teatro_apresentacoes]`.
 *
 * Concentra toda a leitura de `$_GET` e a mescla com os atributos do shortcode,
 * que antes estava espalhada pelo início de `PresentationsShortcode::render()`.
 * As query vars são prefixadas (`tap_*`) para não colidir com a query principal.
 */

namespace TeatroMusicadoSP\Customizations\Presentations;

use TeatroMusicadoSP\Customizations\Presentations\Filters\PresentationFilters;
use TeatroMusicadoSP\Customizations\Presentations\Grouping\GroupingModes;
use TeatroMusicadoSP\Customizations\Presentations\Schema\PresentationsSchema;

defined( 'ABSPATH' ) or die( 'No script kiddies please!' );

final class PresentationsRequest
{
    const QV_SEARCH           = 'tap_s';
    const QV_PAGED            = 'tap_paged';
    const QV_GROUP            = 'tap_group';
    const QV_ORDERBY          = 'tap_orderby';
    const QV_ORDER            = 'tap_order';
    const QV_SUBMITTED        = 'tap_go';
    const QV_RESULTS_PER_PAGE = 'tap_rpp';

    /**
     * Tamanhos de página aceitos pelo seletor "Resultados por página" (modo
     * plano e agrupado); `0` = "Sem Paginação", que só vale no modo agrupado
     * (ver `NO_PAGINATION`).
     */
    const RESULTS_PER_PAGE_OPTIONS = [ 0, 50, 100, 200, 500, 1000 ];

    /**
     * Valor de "Sem Paginação" em `RESULTS_PER_PAGE_OPTIONS`. Só é aceito no
     * modo agrupado: no plano, a tabela inteira (~25 mil linhas) estoura a
     * memória do PHP e seria inutilizável no navegador — cai para
     * `DEFAULT_RESULTS_PER_PAGE` (ver `results_per_page_for()`).
     */
    const NO_PAGINATION = 0;

    /** Tamanho de página padrão quando o visitante não escolheu nenhum. */
    const DEFAULT_RESULTS_PER_PAGE = 100;

    /** @var array<string,mixed> */
    private $get;

    /** @var array<string,mixed> */
    private $atts;

    /**
     * @param array<string,mixed> $get  Normalmente `$_GET`.
     * @param array<string,mixed> $atts Já passado por `shortcode_atts()`.
     */
    public function __construct( array $get, array $atts ) {
        $this->get  = $get;
        $this->atts = $atts;
    }

    public function has_request_search(): bool {
        return isset( $this->get[ self::QV_SEARCH ] );
    }

    /**
     * O visitante já submeteu o formulário ao menos uma vez? Enquanto for `false`,
     * o shortcode não consulta o banco — a tabela só carrega a partir do 1º submit.
     * O `<form>` sempre inclui um `<input type="hidden" name="tap_go" value="1">`,
     * então qualquer submit (botão ou programático) traz o marcador.
     */
    public function has_submitted(): bool {
        return isset( $this->get[ self::QV_SUBMITTED ] );
    }

    /**
     * A busca digitada pelo visitante prevalece sobre o atributo do shortcode.
     */
    public function search(): string {
        if ( $this->has_request_search() ) {
            return sanitize_text_field( wp_unslash( $this->get[ self::QV_SEARCH ] ) );
        }
        return (string) ( $this->atts['search'] ?? '' );
    }

    public function page(): int {
        return isset( $this->get[ self::QV_PAGED ] ) ? max( 1, (int) $this->get[ self::QV_PAGED ] ) : 1;
    }

    /**
     * Tamanho de página do seletor "Resultados por página" (`0` = "Sem
     * Paginação", só no modo agrupado), usado pelos dois modos. A escolha do
     * visitante (`tap_rpp`) prevalece; na ausência dela, cai para o atributo
     * `per_page` do shortcode só se ele já for um dos valores aceitos —
     * senão (ex.: o padrão antigo, 25), usa `DEFAULT_RESULTS_PER_PAGE`.
     */
    public function results_per_page(): int {
        if ( isset( $this->get[ self::QV_RESULTS_PER_PAGE ] ) ) {
            $value = self::results_per_page_for( (int) $this->get[ self::QV_RESULTS_PER_PAGE ], $this->is_grouped() );
            if ( in_array( $value, self::RESULTS_PER_PAGE_OPTIONS, true ) ) {
                return $value;
            }
        }
        $attr_value = (int) ( $this->atts['per_page'] ?? 0 );
        if ( $attr_value > 0 && in_array( $attr_value, self::RESULTS_PER_PAGE_OPTIONS, true ) ) {
            return $attr_value;
        }
        return self::DEFAULT_RESULTS_PER_PAGE;
    }

    /**
     * O visitante escolheu a ordenação nesta requisição (query var `tap_orderby`)?
     * A ordenação só existe no modo agrupado — no modo plano é sempre `false`.
     */
    public function has_request_orderby(): bool {
        return $this->is_grouped() && isset( $this->get[ self::QV_ORDERBY ] );
    }

    /**
     * Coluna de ordenação.
     *
     * Modo agrupado: a escolha do visitante (`tap_orderby`), desde que seja uma
     * das opções do modo (`GroupingMode::sortable_columns()`); senão a 1ª delas.
     * Modo plano: não há ordenação escolhível — vale o atributo `orderby` do
     * shortcode (se for uma coluna ordenável), senão `presentationDate`.
     *
     * Não usar `sanitize_key()`: ele força minúsculas e quebraria chaves camelCase
     * como `presentationDate`. A validação é por match exato na whitelist.
     */
    public function orderby(): string {
        $mode = GroupingModes::get( $this->group() );
        if ( null !== $mode ) {
            if ( $this->has_request_orderby() ) {
                $key = sanitize_text_field( wp_unslash( $this->get[ self::QV_ORDERBY ] ) );
                if ( $mode->is_sortable( $key ) ) {
                    return $key;
                }
            }
            return (string) array_key_first( $mode->sortable_columns() );
        }

        $attr = (string) ( $this->atts['orderby'] ?? '' );
        return PresentationsSchema::is_orderable( $attr ) ? $attr : 'presentationDate';
    }

    /**
     * Direção da ordenação: `tap_order` só é lido no modo agrupado; no modo
     * plano vale o atributo `order` do shortcode.
     */
    public function order(): string {
        if ( $this->is_grouped() && isset( $this->get[ self::QV_ORDER ] ) ) {
            return strtoupper( sanitize_text_field( wp_unslash( $this->get[ self::QV_ORDER ] ) ) ) === 'DESC' ? 'DESC' : 'ASC';
        }
        return strtoupper( (string) ( $this->atts['order'] ?? 'ASC' ) ) === 'DESC' ? 'DESC' : 'ASC';
    }

    /**
     * Modo de agrupamento pedido, ou `''` se ausente/inválido.
     */
    public function group(): string {
        $group = isset( $this->get[ self::QV_GROUP ] )
            ? sanitize_key( wp_unslash( $this->get[ self::QV_GROUP ] ) )
            : '';
        return GroupingModes::has( $group ) ? $group : '';
    }

    public function is_grouped(): bool {
        return '' !== $this->group();
    }

    /**
     * Tamanho de página efetivo para o modo: "Sem Paginação" (`NO_PAGINATION`)
     * fora do modo agrupado vira `DEFAULT_RESULTS_PER_PAGE`; qualquer outro
     * valor passa intacto (a whitelist é checada por quem chama). Usado pela
     * página e pela rota REST plana.
     */
    public static function results_per_page_for( int $value, bool $is_grouped ): int {
        return ( self::NO_PAGINATION === $value && ! $is_grouped ) ? self::DEFAULT_RESULTS_PER_PAGE : $value;
    }

    /**
     * Filtros por coluna: o atributo legado `theater` e o intervalo de datas
     * (`date_from`/`date_to`) formam a base; a query var `tap_f`/`tap_from`/
     * `tap_to` (escolhas do visitante) sobrescreve.
     */
    public function filters(): PresentationFilters {
        $from_atts = PresentationFilters::from_array(
            [
                'presentationTheater'          => (string) ( $this->atts['theater'] ?? '' ),
                PresentationFilters::DATE_FROM => (string) ( $this->atts['date_from'] ?? '' ),
                PresentationFilters::DATE_TO   => (string) ( $this->atts['date_to'] ?? '' ),
            ]
        );

        $from_query = PresentationFilters::from_query( $this->get );

        return PresentationFilters::from_array(
            array_merge(
                $from_atts->values(),
                [
                    PresentationFilters::DATE_FROM => $from_query->date_from() ?? $from_atts->date_from() ?? '',
                    PresentationFilters::DATE_TO   => $from_query->date_to() ?? $from_atts->date_to() ?? '',
                ],
                $from_query->values()
            )
        );
    }
}
