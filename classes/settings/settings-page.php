<?php

namespace TeatroMusicadoSP\Customizations\Settings;

use TeatroMusicadoSP\Customizations\Contracts\Module;
use TeatroMusicadoSP\Customizations\Traits\Singleton;
use TeatroMusicadoSP\Customizations\Presentations\PresentationsRepository;
use TeatroMusicadoSP\Customizations\Presentations\Sync\PresentationsReconciler;
use TeatroMusicadoSP\Customizations\Presentations\Sync\PresentationsSync;
use TeatroMusicadoSP\Customizations\Presentations\Sync\SyncState;

// Evita acesso direto ao arquivo
defined( 'ABSPATH' ) or die( 'No script kiddies please!' );

/**
 * Página "Espetáculos" (item próprio no menu lateral do painel): liga e desliga as
 * funcionalidades opcionais do plugin (ver Features — só "Como citar" e a
 * sincronização automática; os demais módulos estão sempre ativos), mostra o
 * estado da sincronização e oferece a limpeza do cache das consultas.
 *
 * É registrada antes da checagem do Tainacan em Plugin::boot() — assim ela
 * continua acessível (somente leitura) mesmo com o Tainacan inativo.
 */
final class SettingsPage implements Module
{
    use Singleton;

    const PAGE_SLUG     = 'teatromusicadosp-settings';
    const OPTION_GROUP  = 'tmsp_customizations_settings';
    const CAPABILITY    = 'manage_options';
    const ASSET_HANDLE  = 'tmsp-customizations-settings';

    /** admin-post: apaga o cache (transients) das consultas de apresentações. */
    const CLEAR_CACHE_ACTION = 'tmsp_presentations_clear_cache';

    /** Parâmetro do redirecionamento após limpar o cache (nº de consultas removidas). */
    const CACHE_CLEARED_ARG = 'tmsp_cache_cleared';

    public function register(): void
    {
        add_action( 'admin_menu', array( $this, 'add_menu' ) );
        add_action( 'admin_init', array( $this, 'register_setting' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
        add_filter(
            'plugin_action_links_' . plugin_basename( TMSP_CUSTOMIZATIONS_FILE ),
            array( $this, 'add_action_link' )
        );
        add_action(
            'update_option_' . Features::OPTION,
            array( $this, 'on_features_updated' ),
            10,
            2
        );
        add_action( 'admin_post_' . self::CLEAR_CACHE_ACTION, array( $this, 'handle_clear_cache' ) );
    }

    public function add_menu(): void
    {
        add_menu_page(
            __( 'Espetáculos', 'customizations-teatromusicadosp' ),
            __( 'Espetáculos', 'customizations-teatromusicadosp' ),
            self::CAPABILITY,
            self::PAGE_SLUG,
            array( $this, 'render' ),
            'dashicons-database',
            26
        );
    }

    /**
     * Endereço da página no painel.
     */
    public static function url(): string
    {
        return admin_url( 'admin.php?page=' . self::PAGE_SLUG );
    }

    public function register_setting(): void
    {
        register_setting(
            self::OPTION_GROUP,
            Features::OPTION,
            array(
                'type'              => 'array',
                'sanitize_callback' => array( Features::get_instance(), 'sanitize' ),
                'default'           => array(),
            )
        );
    }

    /**
     * Atalho "Configurações" na linha do plugin, na lista de plugins.
     *
     * @param string[] $links
     * @return string[]
     */
    public function add_action_link( array $links ): array
    {
        $url = self::url();

        array_unshift(
            $links,
            sprintf(
                '<a href="%s">%s</a>',
                esc_url( $url ),
                esc_html__( 'Configurações', 'customizations-teatromusicadosp' )
            )
        );

        return $links;
    }

    public function enqueue_assets( string $hook_suffix ): void
    {
        if ( 'toplevel_page_' . self::PAGE_SLUG !== $hook_suffix ) {
            return;
        }

        $path = TMSP_CUSTOMIZATIONS_PATH . 'assets/';
        $url  = TMSP_CUSTOMIZATIONS_URL . 'assets/';

        wp_enqueue_style(
            self::ASSET_HANDLE,
            $url . 'settings.css',
            array(),
            (string) filemtime( $path . 'settings.css' )
        );
    }

    /**
     * Ao salvar: (des)agenda a conferência a cada 3 dias conforme a
     * sincronização. Ao religá-la, a próxima conferência é antecipada para
     * daqui a 1 minuto (fora desta requisição): enquanto esteve desligada os
     * hooks não rodaram, e as edições feitas no Tainacan nesse intervalo só
     * chegam à tabela por uma conferência completa.
     *
     * @param mixed $old_value
     * @param mixed $new_value
     */
    public function on_features_updated( $old_value, $new_value ): void
    {
        $features = Features::get_instance();
        $features->flush();

        $old = is_array( $old_value ) ? $old_value : array();
        $new = is_array( $new_value ) ? $new_value : array();

        $resumed = ! $features->is_enabled_in( $old, Features::SYNC_KEY )
            && $features->is_enabled_in( $new, Features::SYNC_KEY );

        if ( $resumed && PresentationsReconciler::sync_active() ) {
            wp_clear_scheduled_hook( PresentationsReconciler::RECONCILE_EVENT );
            wp_schedule_event(
                time() + MINUTE_IN_SECONDS,
                PresentationsReconciler::SCHEDULE,
                PresentationsReconciler::RECONCILE_EVENT
            );
        }

        PresentationsReconciler::ensure_schedule();
    }

    /**
     * Botão "Limpar cache das consultas": apaga os transients das consultas
     * e invalida as chaves já calculadas (a versão dos dados faz parte de
     * todas elas — cobre também um object cache persistente). A tabela, o
     * schema e a trava de instalação não são tocados; o cache continua ligado
     * e é refeito nas próximas consultas.
     */
    public function handle_clear_cache(): void
    {
        if ( ! current_user_can( self::CAPABILITY ) ) {
            wp_die( esc_html__( 'Sem permissão.', 'customizations-teatromusicadosp' ), 403 );
        }
        check_admin_referer( self::CLEAR_CACHE_ACTION );

        $cleared = $this->clear_presentations_cache();
        PresentationsRepository::bump_data_version();
        SyncState::log( 'cache', array( 'cleared' => $cleared ) );

        wp_safe_redirect( add_query_arg( self::CACHE_CLEARED_ARG, $cleared, self::url() ) );
        exit;
    }

    /**
     * Apaga os transients das apresentações (consultas e facetas, prefixo
     * tmsp_pres_).
     *
     * @return int Quantas consultas em cache foram removidas.
     */
    private function clear_presentations_cache(): int
    {
        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery
        $cleared = (int) $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like( '_transient_tmsp_pres_' ) . '%'
            )
        );
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like( '_transient_timeout_tmsp_pres_' ) . '%'
            )
        );
        // phpcs:enable

        return $cleared;
    }

    /**
     * Textos de cada funcionalidade e sub-opção (rótulo e descrição).
     *
     * @return array<string,array{label:string,description:string}>
     */
    private function copy(): array
    {
        $d = 'customizations-teatromusicadosp';

        return array(
            Features::BIBLIOGRAPHIC_KEY => array(
                'label'       => __( 'Bloco "Como citar"', $d ),
                'description' => __( 'Adiciona a referência bibliográfica ao final da página de cada item.', $d ),
            ),
            Features::SYNC_KEY => array(
                'label'       => __( 'Sincronização Automática com Tainacan', $d ),
                'description' => __( 'Atualiza a tabela de apresentações a cada item salvo no Tainacan e confere tudo a cada 3 dias. Desligue durante manutenções ou falhas do Tainacan para que a tabela não receba dados com erro; ao religar, uma conferência completa roda em seguida. Requer a carga inicial (botão abaixo).', $d ),
            ),
        );
    }

    public function render(): void
    {
        if ( ! current_user_can( self::CAPABILITY ) ) {
            return;
        }

        $features  = Features::get_instance();
        $copy      = $this->copy();
        $tainacan  = PresentationsRepository::is_tainacan_available();
        $read_only = ! $tainacan;

        ?>
        <div class="wrap tmsp-settings">
            <h1><?php esc_html_e( 'Espetáculos — Configurações', 'customizations-teatromusicadosp' ); ?></h1>

            <?php
            // Fora de Configurações o WP não mostra sozinho o aviso "Configurações salvas".
            settings_errors();
            ?>

            <?php if ( isset( $_GET[ self::CACHE_CLEARED_ARG ] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
                <div class="notice notice-success is-dismissible">
                    <p>
                        <?php
                        echo esc_html(
                            sprintf(
                                /* translators: %d: número de consultas em cache removidas */
                                __( 'Cache das consultas limpo (%d consulta(s) removida(s)). Os dados da tabela não foram alterados.', 'customizations-teatromusicadosp' ),
                                absint( $_GET[ self::CACHE_CLEARED_ARG ] ) // phpcs:ignore WordPress.Security.NonceVerification
                            )
                        );
                        ?>
                    </p>
                </div>
            <?php endif; ?>

            <?php if ( $read_only ) : ?>
                <div class="notice notice-error inline">
                    <p>
                        <?php
                        esc_html_e(
                            'O Tainacan não está instalado e ativo. As funcionalidades dependem dele e não podem ser alteradas até que seja ativado.',
                            'customizations-teatromusicadosp'
                        );
                        ?>
                    </p>
                </div>
            <?php endif; ?>

            <p class="description">
                <?php esc_html_e( 'As demais funcionalidades do plugin estão sempre ativas.', 'customizations-teatromusicadosp' ); ?>
            </p>

            <form method="post" action="options.php">
                <?php settings_fields( self::OPTION_GROUP ); ?>

                <ul class="tmsp-features">
                    <?php foreach ( $features->keys() as $key ) : ?>
                        <li class="tmsp-feature">
                            <?php $this->render_toggle( $key, $copy[ $key ], $features->is_enabled( $key ), $read_only ); ?>
                        </li>
                    <?php endforeach; ?>
                </ul>

                <?php
                if ( ! $read_only ) {
                    submit_button( __( 'Salvar alterações', 'customizations-teatromusicadosp' ) );
                }
                ?>
            </form>

            <?php
            if ( $tainacan ) {
                // Cache antes do estado da sincronização, que termina no log.
                $this->render_cache_tools();
                $this->render_sync_status();
            }
            ?>
        </div>
        <?php
    }

    /**
     * Estado da sincronização Tainacan → tabela e botão de conferência/carga.
     */
    private function render_sync_status(): void
    {
        $source     = PresentationsRepository::source();
        $from_csv   = PresentationsRepository::SOURCE_CSV === $source;
        $last_hook  = get_option( PresentationsSync::LAST_RUN_OPTION );
        $next       = wp_next_scheduled( PresentationsReconciler::RECONCILE_EVENT );
        $log        = array_slice( SyncState::recent_log(), 0, 10 );
        $format     = get_option( 'date_format' ) . ' H:i';

        ?>
        <h2><?php esc_html_e( 'Estado da sincronização com o Tainacan', 'customizations-teatromusicadosp' ); ?></h2>

        <table class="widefat striped tmsp-sync-status">
            <tbody>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Fonte dos dados', 'customizations-teatromusicadosp' ); ?></th>
                    <td><?php echo esc_html( $from_csv ? __( 'Dados de exemplo (CSV)', 'customizations-teatromusicadosp' ) : __( 'Tainacan — coleção Espetáculos', 'customizations-teatromusicadosp' ) ); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Sincronização automática', 'customizations-teatromusicadosp' ); ?></th>
                    <td><?php echo esc_html( PresentationsReconciler::sync_active() ? __( 'Ativa', 'customizations-teatromusicadosp' ) : __( 'Inativa', 'customizations-teatromusicadosp' ) ); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Próxima conferência', 'customizations-teatromusicadosp' ); ?></th>
                    <td><?php echo esc_html( $next ? wp_date( $format, $next ) : '—' ); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Última atualização por edição', 'customizations-teatromusicadosp' ); ?></th>
                    <td><?php echo esc_html( is_array( $last_hook ) ? $this->summarize( $last_hook ) : '—' ); ?></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Fila / novas tentativas', 'customizations-teatromusicadosp' ); ?></th>
                    <td><?php echo esc_html( SyncState::queue_size() . ' / ' . SyncState::retry_size() ); ?></td>
                </tr>
            </tbody>
        </table>

        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr( PresentationsReconciler::MANUAL_ACTION ); ?>" />
            <?php wp_nonce_field( PresentationsReconciler::MANUAL_ACTION ); ?>
            <?php
            submit_button(
                $from_csv
                    ? __( 'Fazer a carga inicial a partir do Tainacan', 'customizations-teatromusicadosp' )
                    : __( 'Conferir agora', 'customizations-teatromusicadosp' ),
                'secondary',
                'submit',
                false
            );
            ?>
            <p class="description">
                <?php
                echo esc_html(
                    $from_csv
                        ? __( 'Substitui os dados de exemplo pelos espetáculos publicados no Tainacan e liga a sincronização. A tabela anterior é guardada.', 'customizations-teatromusicadosp' )
                        : __( 'Compara a tabela com o Tainacan e corrige as diferenças. Com muitos itens, pode levar alguns segundos.', 'customizations-teatromusicadosp' )
                );
                ?>
            </p>
        </form>

        <?php if ( $log ) : ?>
            <h3><?php esc_html_e( 'Últimas execuções', 'customizations-teatromusicadosp' ); ?></h3>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th><?php esc_html_e( 'Quando (UTC)', 'customizations-teatromusicadosp' ); ?></th>
                        <th><?php esc_html_e( 'Origem', 'customizations-teatromusicadosp' ); ?></th>
                        <th><?php esc_html_e( 'Resultado', 'customizations-teatromusicadosp' ); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ( $log as $entry ) : ?>
                        <tr>
                            <td><?php echo esc_html( (string) ( $entry['time'] ?? '' ) ); ?></td>
                            <td><?php echo esc_html( (string) ( $entry['origin'] ?? '' ) ); ?></td>
                            <td><?php echo esc_html( $this->summarize( $entry ) ); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        <?php
    }

    /**
     * Botão "Limpar cache das consultas" (ver handle_clear_cache()).
     */
    private function render_cache_tools(): void
    {
        ?>
        <h2><?php esc_html_e( 'Cache das consultas', 'customizations-teatromusicadosp' ); ?></h2>

        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr( self::CLEAR_CACHE_ACTION ); ?>" />
            <?php wp_nonce_field( self::CLEAR_CACHE_ACTION ); ?>
            <?php submit_button( __( 'Limpar cache das consultas', 'customizations-teatromusicadosp' ), 'secondary', 'submit', false ); ?>
            <p class="description">
                <?php esc_html_e( 'Use depois de grandes alterações em massa nos dados, para que a tabela e os filtros do site reflitam o conteúdo atual na hora. Apaga só as consultas guardadas em cache — a tabela de apresentações e os dados não são apagados, e o cache continua ativo.', 'customizations-teatromusicadosp' ); ?>
            </p>
        </form>
        <?php
    }

    /**
     * Resumo em uma linha de uma entrada do log de sincronização.
     *
     * @param array<string,mixed> $entry
     */
    private function summarize( array $entry ): string
    {
        if ( ! empty( $entry['error'] ) ) {
            return sprintf( __( 'Erro: %s', 'customizations-teatromusicadosp' ), (string) $entry['error'] );
        }
        if ( isset( $entry['queued'] ) ) {
            return sprintf( __( '%d espetáculo(s) enviados para a fila', 'customizations-teatromusicadosp' ), (int) $entry['queued'] );
        }

        $parts = array();
        $labels = array(
            'inserted'   => __( 'inseridos', 'customizations-teatromusicadosp' ),
            'updated'    => __( 'atualizados', 'customizations-teatromusicadosp' ),
            'deleted'    => __( 'removidos', 'customizations-teatromusicadosp' ),
            'unchanged'  => __( 'sem mudança', 'customizations-teatromusicadosp' ),
            'table_rows' => __( 'linhas na tabela', 'customizations-teatromusicadosp' ),
            'cleared'    => __( 'consultas em cache removidas', 'customizations-teatromusicadosp' ),
        );
        foreach ( $labels as $key => $label ) {
            if ( isset( $entry[ $key ] ) && is_scalar( $entry[ $key ] ) ) {
                $parts[] = $entry[ $key ] . ' ' . $label;
            }
        }
        if ( ! empty( $entry['time'] ) && ! isset( $entry['origin'] ) ) {
            array_unshift( $parts, (string) $entry['time'] . ' UTC —' );
        }

        return $parts ? implode( ', ', $parts ) : '—';
    }

    /**
     * Um interruptor (checkbox estilizado) com rótulo e descrição.
     *
     * @param array{label:string,description:string} $text
     */
    private function render_toggle( string $key, array $text, bool $checked, bool $disabled ): void
    {
        $name = Features::OPTION . '[' . $key . ']';
        $id   = 'tmsp-feature-' . $key;

        ?>
        <label class="tmsp-toggle" for="<?php echo esc_attr( $id ); ?>">
            <input
                type="checkbox"
                id="<?php echo esc_attr( $id ); ?>"
                name="<?php echo esc_attr( $name ); ?>"
                value="1"
                data-key="<?php echo esc_attr( $key ); ?>"
                <?php checked( $checked ); ?>
                <?php disabled( $disabled ); ?>
            />
            <span class="tmsp-toggle__track" aria-hidden="true"></span>
            <span class="tmsp-toggle__text">
                <strong><?php echo esc_html( $text['label'] ); ?></strong>
                <span class="description"><?php echo esc_html( $text['description'] ); ?></span>
            </span>
        </label>
        <?php
    }
}
