<?php
/**
 * Renderiza o "casco" do shortcode: a `<div>` raiz com os `data-*` que o
 * `assets/presentations.js` lê, o container da tabela, a paginação
 * (`paginate_links()`) e o parágrafo de contagem (logo acima da tabela).
 *
 * O `<form>` de filtros e a tabela em si chegam prontos (`form_html` /
 * `table_html` — este último já inclui a mensagem de "nada encontrado"
 * quando não há linhas, ver `ResultsContentRenderer`).
 */

namespace TeatroMusicadoSP\Customizations\Presentations\Rendering;

use TeatroMusicadoSP\Customizations\Presentations\PresentationsRequest;
use TeatroMusicadoSP\Customizations\Presentations\Filters\PresentationFilters;

defined( 'ABSPATH' ) or die( 'No script kiddies please!' );

final class ResultsViewRenderer
{
    /**
     * Contador de espetáculos ("N espetáculos") da barra de resultados.
     * Desativado por ora a pedido (2026-12-02): não é renderizado, e o JS já
     * ignora o elemento ausente. Os contadores de representações e do
     * agrupamento seguem ativos. Para reativar, volte para `true`.
     */
    const SHOW_TOTAL_COUNT = false;

    /** @var string */
    private $rest_url;

    /** @var string */
    private $page_url;

    public function __construct( string $rest_url, string $page_url ) {
        $this->rest_url = $rest_url;
        $this->page_url = $page_url;
    }

    /**
     * @param array{
     *   is_grouped:bool,
     *   submitted:bool,
     *   rows:array<int,array<string,mixed>>,
     *   total:int,
     *   sessions:int,
     *   group_count_text:string,
     *   total_pages:int,
     *   paged:int,
     *   results_per_page:int,
     *   orderby:string,
     *   order:string,
     *   search:string,
     *   has_request_search:bool,
     *   group:string,
     *   filters:PresentationFilters,
     *   form_html:string,
     *   table_html:string
     * } $ctx
     */
    public function render( array $ctx ): string {
        $is_grouped  = (bool) $ctx['is_grouped'];
        $total       = (int) $ctx['total'];
        $sessions    = (int) ( $ctx['sessions'] ?? 0 );
        $total_pages = (int) $ctx['total_pages'];
        $paged       = (int) $ctx['paged'];
        $has_request_orderby = ! empty( $ctx['has_request_orderby'] );
        $submitted           = ! empty( $ctx['submitted'] );
        /** @var PresentationFilters $filters */
        $filters = $ctx['filters'];

        ob_start();
        ?>
        <div
            class="teatro-apresentacoes alignfull"
            data-rest="<?php echo esc_url( $this->rest_url ); ?>"
            data-submitted="<?php echo esc_attr( $submitted ? '1' : '' ); ?>"
            data-orderby="<?php echo esc_attr( (string) $ctx['orderby'] ); ?>"
            data-order="<?php echo esc_attr( strtoupper( (string) $ctx['order'] ) === 'DESC' ? 'DESC' : 'ASC' ); ?>"
            data-preset-search="<?php echo esc_attr( $ctx['has_request_search'] ? '' : (string) $ctx['search'] ); ?>"
            data-group="<?php echo esc_attr( $is_grouped ? (string) $ctx['group'] : '' ); ?>"
            data-sort-columns="<?php echo esc_attr( (string) wp_json_encode( FilterFormRenderer::sort_options_by_mode() ) ); ?>"
        >
            <?php echo $ctx['form_html']; // phpcs:ignore WordPress.Security.EscapeOutput ?>

            <div class="teatro-apresentacoes__results-bar">
                <?php if ( self::SHOW_TOTAL_COUNT ) : ?>
                <h3 
                 class="teatro-apresentacoes__count" role="status"<?php echo $submitted ? '' : ' hidden'; ?>>
                    <?php
                    echo esc_html(
                        sprintf(
                            /* translators: %s: total de espetáculos. */
                            _n( '%s espetáculo', '%s espetáculos', $total, 'customizations-teatromusicadosp' ),
                            number_format_i18n( $total )
                        )
                    );
                    ?>
                </h3>
                <?php endif; ?>
                <?php // Soma de representações (presentationSessionsN) do resultado filtrado inteiro, ao lado do nº de espetáculos. ?>
                <h3 id="teatro-apresentacoes-sessions-count" class="teatro-apresentacoes__count" role="status"<?php echo $submitted ? '' : ' hidden'; ?>>
                    <?php
                    echo esc_html(
                        sprintf(
                            /* translators: %s: soma de representações. */
                            _n( '%s representação', '%s representações', $sessions, 'customizations-teatromusicadosp' ),
                            number_format_i18n( $sessions )
                        )
                    );
                    ?>
                </h3>
                <?php // Nº de itens do agrupamento ("12 companhias"); só no modo agrupado. ?>
                <h3 id="teatro-apresentacoes-group-count" class="teatro-apresentacoes__count" role="status"<?php echo $submitted && $is_grouped ? '' : ' hidden'; ?>>
                    <?php echo esc_html( (string) ( $ctx['group_count_text'] ?? '' ) ); ?>
                </h3>
                <?php // Slot do botão "Expandir/Recolher todos" — preenchido por assets/presentations.js no modo agrupado. ?>
                <div class="teatro-apresentacoes__group-actions"></div>
            </div>

            <div id="teatro-apresentacoes-table-wrap" class="teatro-apresentacoes__table-wrap<?php echo $is_grouped ? ' teatro-apresentacoes__table-wrap--grouped' : ''; ?>" aria-live="polite">
                <?php if ( ! $submitted ) : ?>
                    <p class="teatro-apresentacoes__prompt">
                        <?php esc_html_e( 'Use os filtros acima e clique em Buscar para listar os espetáculos.', 'customizations-teatromusicadosp' ); ?>
                    </p>
                <?php else : ?>
                    <?php // table_html já traz a mensagem de "nada encontrado" quando $rows está vazio (ver ResultsContentRenderer). ?>
                    <?php echo $ctx['table_html']; // phpcs:ignore WordPress.Security.EscapeOutput ?>
                <?php endif; ?>
            </div>

            <?php if ( $submitted ) : ?>
                <div class="teatro-apresentacoes__pagination-bar">
                    <?php if ( $total_pages > 1 ) : ?>
                        <nav id="teatro-apresentacoes-pagination" class="teatro-apresentacoes__pagination" aria-label="<?php esc_attr_e( 'Paginação', 'customizations-teatromusicadosp' ); ?>">
                            <?php
                            echo wp_kses_post(
                                (string) paginate_links(
                                    [
                                        'base'      => add_query_arg( PresentationsRequest::QV_PAGED, '%#%', $this->page_url ),
                                        'format'    => '',
                                        'current'   => $paged,
                                        'total'     => $total_pages,
                                        'add_args'  => $this->pagination_args(
                                        $filters,
                                        (string) $ctx['group'],
                                        (bool) $ctx['has_request_search'],
                                        (string) $ctx['search'],
                                        $has_request_orderby,
                                        (string) $ctx['orderby'],
                                        (string) $ctx['order'],
                                        (int) $ctx['results_per_page']
                                    ),
                                        'prev_text' => __( '&laquo; Anterior', 'customizations-teatromusicadosp' ),
                                        'next_text' => __( 'Próxima &raquo;', 'customizations-teatromusicadosp' ),
                                    ]
                                )
                            );
                            ?>
                        </nav>
                    <?php endif; ?>

                    <div class="teatro-apresentacoes__page-size">
                        <label for="teatro-apresentacoes-results-per-page" class="teatro-apresentacoes__search-label">
                            <?php esc_html_e( 'Resultados por página:', 'customizations-teatromusicadosp' ); ?>
                        </label>
                        <select
                            id="teatro-apresentacoes-results-per-page"
                            name="<?php echo esc_attr( PresentationsRequest::QV_RESULTS_PER_PAGE ); ?>"
                            form="teatro-apresentacoes-form"
                        >
                            <?php foreach ( PresentationsRequest::RESULTS_PER_PAGE_OPTIONS as $option ) : ?>
                                <?php
                                // "Sem Paginação" só no modo agrupado: no plano a opção fica
                                // escondida e desativada (o JS a reativa ao trocar de modo).
                                $no_pagination = PresentationsRequest::NO_PAGINATION === $option;
                                $unavailable   = $no_pagination && ! $is_grouped;
                                ?>
                                <option value="<?php echo esc_attr( (string) $option ); ?>" <?php selected( (int) $ctx['results_per_page'], $option ); ?><?php echo $no_pagination ? ' data-grouped-only="1"' : ''; ?><?php echo $unavailable ? ' disabled hidden' : ''; ?>>
                                    <?php echo $no_pagination
                                        ? esc_html__( 'Sem Paginação', 'customizations-teatromusicadosp' )
                                        : esc_html( number_format_i18n( $option ) ); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" form="teatro-apresentacoes-form" class="teatro-apresentacoes__button-page-size">
                            <?php esc_html_e( 'Aplicar', 'customizations-teatromusicadosp' ); ?>
                        </button>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Args extra dos links de paginação: preserva busca, filtros e agrupamento
     * ativos para quem navega sem JavaScript.
     *
     * @return array<string,mixed>
     */
    private function pagination_args(
        PresentationFilters $filters,
        string $group,
        bool $has_request_search,
        string $search,
        bool $has_request_orderby = false,
        string $orderby = 'presentationDate',
        string $order = 'ASC',
        int $results_per_page = PresentationsRequest::DEFAULT_RESULTS_PER_PAGE
    ): array {
        $args = $filters->to_query_args();

        // A paginação só existe depois do 1º submit — preserva o marcador para
        // quem navega sem JavaScript.
        $args[ PresentationsRequest::QV_SUBMITTED ] = '1';

        if ( $has_request_search ) {
            $args[ PresentationsRequest::QV_SEARCH ] = $search;
        }

        if ( '' !== $group ) {
            $args[ PresentationsRequest::QV_GROUP ] = $group;
        }

        if ( $has_request_orderby ) {
            $args[ PresentationsRequest::QV_ORDERBY ] = $orderby;
            $args[ PresentationsRequest::QV_ORDER ]   = strtoupper( $order ) === 'DESC' ? 'DESC' : 'ASC';
        }

        // Preserva o tamanho de página escolhido ao navegar entre páginas sem
        // JavaScript (senão cada clique voltaria ao padrão).
        if ( PresentationsRequest::DEFAULT_RESULTS_PER_PAGE !== $results_per_page ) {
            $args[ PresentationsRequest::QV_RESULTS_PER_PAGE ] = $results_per_page;
        }

        return $args;
    }
}
