<?php

namespace TeatroMusicadoSP\Customizations\MetadataTypes\SlugId;

use TeatroMusicadoSP\Customizations\Contracts\Module;
use TeatroMusicadoSP\Customizations\Traits\Singleton;
use TeatroMusicadoSP\Customizations\References\TainacanIds;

// Evita acesso direto ao arquivo
defined( 'ABSPATH' ) or die( 'No script kiddies please!' );

/**
 * Slug ID automático e slug do WordPress = Slug ID.
 *
 * 1. Item novo (criado no admin como `auto-draft`) e sem Slug ID recebe o
 *    maior Slug ID da sua coleção + 1. A conta inclui lixeira e rascunhos,
 *    para nunca repetir um número que já existiu. O campo continua editável.
 *    O formulário do Tainacan relê os metadados logo depois de criar o
 *    rascunho, então o valor já aparece preenchido.
 *
 * 2. Ao salvar (publicar/atualizar) um item com Slug ID numérico, o
 *    `post_name` passa a ser esse número. O sufixo "-2" que o WordPress põe em
 *    slugs numéricos sem conflito real é removido por
 *    RegisterMetadatas::filter_post_slug().
 *
 * Os números vêm do banco legado e não são sequenciais: por isso "maior + 1",
 * e não "último criado + 1".
 */
class SlugIdAutoAssign implements Module {

    use Singleton;

    /** Segundos de espera pelo lock por coleção. */
    const LOCK_TIMEOUT = 5;

    public function register(): void {
        add_action( 'tainacan-insert', array( $this, 'assign_on_create' ) );
        add_action( 'tainacan-pre-insert-tainacan-item', array( $this, 'sync_post_name' ) );
    }

    /**
     * Preenche o Slug ID de um item recém-criado no admin.
     *
     * @param mixed $obj Entidade salva pelo Tainacan (só itens interessam).
     */
    public function assign_on_create( $obj ): void {
        if ( ! $obj instanceof \Tainacan\Entities\Item || 'auto-draft' !== $obj->get_status() ) {
            return;
        }

        $item_id = (int) $obj->get_id();
        if ( ! $item_id || '' !== $this->current_value( $item_id ) ) {
            return;
        }

        $collection = $obj->get_collection();
        $metadatum  = tainacan_metadata()->fetch( TainacanIds::META_SLUG_ID );
        if ( ! $collection || ! $metadatum instanceof \Tainacan\Entities\Metadatum ) {
            return;
        }

        global $wpdb;
        $post_type = $collection->get_db_identifier();
        $lock      = 'tmsp_slug_id_' . $post_type;

        // Evita que dois itens criados ao mesmo tempo recebam o mesmo número.
        $locked = (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_TIMEOUT ) );

        try {
            $item_metadata = new \Tainacan\Entities\Item_Metadata_Entity( $obj, $metadatum );
            $item_metadata->set_value( $this->next_value( $post_type, $item_id ) );

            if ( $item_metadata->validate() ) {
                tainacan_item_metadata()->insert( $item_metadata );
            }
        } finally {
            if ( $locked ) {
                $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
            }
        }
    }

    /**
     * Copia o Slug ID para o `post_name` antes do `wp_insert_post`.
     *
     * Este hook roda depois de o Tainacan copiar as propriedades mapeadas
     * (inclusive `slug`) para o WP_Post, por isso escreve direto nele.
     *
     * @param \Tainacan\Entities\Item $item
     */
    public function sync_post_name( $item ): void {
        if ( ! $item instanceof \Tainacan\Entities\Item || 'auto-draft' === $item->get_status() ) {
            return;
        }

        $item_id = (int) $item->get_id();
        if ( ! $item_id ) {
            return;
        }

        $value = $this->current_value( $item_id );
        if ( '' === $value || ! is_numeric( $value ) ) {
            return;
        }

        $item->WP_Post->post_name = (string) (int) $value;
    }

    /** Slug ID gravado no item ('' quando não há). */
    private function current_value( int $item_id ): string {
        return trim( (string) get_post_meta( $item_id, (string) TainacanIds::META_SLUG_ID, true ) );
    }

    /** Maior Slug ID da coleção (todos os status) + 1; coleção vazia começa em 1. */
    private function next_value( string $post_type, int $item_id ): int {
        global $wpdb;

        $max = $wpdb->get_var( $wpdb->prepare(
            "SELECT MAX(CAST(pm.meta_value AS UNSIGNED))
            FROM {$wpdb->postmeta} pm
            INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
            WHERE pm.meta_key = %s
            AND p.post_type = %s
            AND p.ID != %d",
            (string) TainacanIds::META_SLUG_ID, $post_type, $item_id
        ) );

        return (int) $max + 1;
    }
}
