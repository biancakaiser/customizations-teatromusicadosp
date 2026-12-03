<?php

namespace TeatroMusicadoSP\Customizations\Settings;

use TeatroMusicadoSP\Customizations\Traits\Singleton;
use TeatroMusicadoSP\Customizations\Blocks\Bibliographic;
use TeatroMusicadoSP\Customizations\MetadataTypes\RegisterMetadatas;
use TeatroMusicadoSP\Customizations\MetadataTypes\SlugId\SlugIdAutoAssign;
use TeatroMusicadoSP\Customizations\Presentations\PresentationsRepository;
use TeatroMusicadoSP\Customizations\Presentations\PresentationsShortcode;
use TeatroMusicadoSP\Customizations\Presentations\Sync\PresentationsReconciler;
use TeatroMusicadoSP\Customizations\Presentations\Sync\PresentationsSync;
use TeatroMusicadoSP\Customizations\RelatedItems\PessoaRelatedItemsOrder;
use TeatroMusicadoSP\Customizations\ViewModes\RegisterViewModes;

// Evita acesso direto ao arquivo
defined( 'ABSPATH' ) or die( 'No script kiddies please!' );

/**
 * Módulos do plugin: os centrais, sempre ativos, e as poucas funcionalidades
 * que o admin pode ligar/desligar na página de configurações.
 *
 * Com o site em produção, só ficam opcionais as funcionalidades que podem ser
 * desligadas sem quebrar o site nem derrubar o desempenho: o bloco "Como
 * citar" e a sincronização automática com o Tainacan (modo manutenção — a
 * tabela de apresentações para de receber dados do Tainacan). Todo o resto
 * (tipo Slug/ID, modos de visualização, ordem dos relacionados, tabela, cache,
 * REST e shortcode de apresentações) é sempre registrado.
 *
 * O estado vive numa única option (array `chave => 0|1`); chave ausente vale
 * "desligado". Chaves de versões anteriores que ainda estejam salvas são
 * ignoradas e somem no próximo salvamento (ver sanitize()).
 */
final class Features
{
    use Singleton;

    const OPTION = 'tmsp_customizations_features';

    /** Bloco "Como citar". */
    const BIBLIOGRAPHIC_KEY = 'bibliographic';

    /** Sincronização automática Tainacan → tabela (hooks + conferência a cada 3 dias). */
    const SYNC_KEY = 'presentations_sync';

    /** @var array<string,int>|null Estado salvo, em cache na requisição. */
    private $state = null;

    /**
     * Módulos sempre registrados (com o Tainacan ativo). Vão como nome de
     * classe para só serem instanciados em Plugin::boot().
     *
     * @return string[]
     */
    public function core_modules(): array
    {
        return array(
            RegisterMetadatas::class,
            SlugIdAutoAssign::class,
            RegisterViewModes::class,
            PessoaRelatedItemsOrder::class,
            PresentationsRepository::class,
            PresentationsReconciler::class,
            PresentationsShortcode::class,
        );
    }

    /**
     * Funcionalidades opcionais e os módulos que cada uma registra. Sem textos
     * traduzíveis de propósito — esta classe é lida no carregamento do arquivo
     * principal, antes do 'init' (rótulos e descrições ficam em SettingsPage).
     *
     * @return array<string,array{modules:string[]}>
     */
    public function definitions(): array
    {
        return array(
            self::BIBLIOGRAPHIC_KEY => array( 'modules' => array( Bibliographic::class ) ),
            self::SYNC_KEY          => array( 'modules' => array( PresentationsSync::class ) ),
        );
    }

    /**
     * Chaves das funcionalidades opcionais.
     *
     * @return string[]
     */
    public function keys(): array
    {
        return array_keys( $this->definitions() );
    }

    /**
     * Estado salvo, como está na option.
     *
     * @return array<string,int>
     */
    public function saved(): array
    {
        if ( null === $this->state ) {
            $saved       = get_option( self::OPTION, array() );
            $this->state = is_array( $saved ) ? array_map( 'intval', $saved ) : array();
        }
        return $this->state;
    }

    /**
     * Descarta o cache de estado (usado após salvar a option).
     */
    public function flush(): void
    {
        $this->state = null;
    }

    /**
     * A funcionalidade opcional está ligada?
     */
    public function is_enabled( string $key ): bool
    {
        return $this->is_enabled_in( $this->saved(), $key );
    }

    /**
     * Mesma regra de is_enabled(), sobre um estado arbitrário (ex.: o valor
     * antigo e o novo de uma atualização da option).
     *
     * @param array<string,mixed> $state
     */
    public function is_enabled_in( array $state, string $key ): bool
    {
        return ! empty( $state[ $key ] );
    }

    /**
     * Classes dos módulos a registrar: os centrais e os das funcionalidades
     * opcionais ligadas.
     *
     * @return string[]
     */
    public function enabled_modules(): array
    {
        $modules = $this->core_modules();

        foreach ( $this->definitions() as $key => $definition ) {
            if ( $this->is_enabled( $key ) ) {
                $modules = array_merge( $modules, $definition['modules'] );
            }
        }

        return $modules;
    }

    /**
     * Normaliza o que veio do formulário: só chaves conhecidas, sempre 0|1.
     *
     * @param mixed $input
     * @return array<string,int>
     */
    public function sanitize( $input ): array
    {
        $input = is_array( $input ) ? $input : array();
        $clean = array();

        foreach ( $this->keys() as $key ) {
            $clean[ $key ] = empty( $input[ $key ] ) ? 0 : 1;
        }

        return $clean;
    }

    /**
     * Estado com todas as chaves no mesmo valor.
     *
     * @return array<string,int>
     */
    public function all( int $value ): array
    {
        return array_fill_keys( $this->keys(), $value );
    }

    /**
     * Instalação que já rodava o plugin antes desta página: sem option salva,
     * mas com o plugin ativo. Liga tudo uma única vez para não desligar o site
     * no deploy. Numa ativação nova o plugin ainda não consta como ativo neste
     * ponto (activate_plugin() só o lista depois do hook de ativação), então
     * nada é semeado aqui; ver on_activation().
     */
    public function maybe_migrate(): void
    {
        if ( false !== get_option( self::OPTION, false ) ) {
            return;
        }

        $basename = plugin_basename( TMSP_CUSTOMIZATIONS_FILE );
        $active   = in_array( $basename, (array) get_option( 'active_plugins', array() ), true )
            || ( is_multisite() && isset( get_site_option( 'active_sitewide_plugins', array() )[ $basename ] ) );

        if ( ! $active ) {
            return;
        }

        add_option( self::OPTION, $this->all( 1 ) );
        $this->flush();
    }

    /**
     * Hook de ativação: "Como citar" ligado e sincronização desligada — ela é
     * ligada pela carga inicial a partir do Tainacan (botão na página de
     * configurações). Não sobrescreve uma escolha anterior, caso o plugin seja
     * reativado. A tabela de apresentações é sempre criada.
     */
    public static function on_activation(): void
    {
        $features = self::get_instance();

        add_option(
            self::OPTION,
            array(
                self::BIBLIOGRAPHIC_KEY => 1,
                self::SYNC_KEY          => 0,
            )
        );
        $features->flush();

        PresentationsRepository::install();
    }
}
