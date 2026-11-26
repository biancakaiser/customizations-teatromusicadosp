<?php
/**
 * Projeção "item de Espetáculos do Tainacan → linha da tabela plana".
 *
 * Lê direto das tabelas do WordPress, numa única consulta por lote, os valores
 * que o Tainacan grava para os metadados mapeados (ver
 * `References\TainacanIds`): relacionamentos e escalares em `postmeta` (chave
 * = ID do metadado), taxonomias em `term_relationships`. A API do Tainacan
 * (`get_metadata()` item a item) daria o mesmo resultado, mas é ordens de
 * grandeza mais lenta para dezenas de milhares de itens.
 *
 * Normalização em 3 níveis: o Espetáculo aponta para uma Montagem e para o
 * Teatro, e é a Montagem que aponta para Peça e Companhia e guarda Idioma e
 * Tipo (Espetáculo → Montagem → Peça/Companhia).
 *
 * Regras (decididas com a equipe do acervo):
 *   - só entra espetáculo `publish` cuja Montagem, Peça, Companhia e Teatro
 *     também estejam `publish` — senão o espetáculo não aparece no resultado e
 *     a linha correspondente deve ser removida da tabela;
 *   - Idioma, Nacionalidades e Tipo são termos "SIGLA | Nome": a coluna guarda
 *     o nome (o que vem depois de " | ") e a coluna oculta `{col}_acronym` a
 *     sigla (NULL se o termo não tem separador) — ver
 *     `PresentationValue::split_acronym()`; sem outra tradução de valores;
 *   - campo vazio vira NULL (os metadados são obrigatórios no Tainacan);
 *   - valor múltiplo inesperado num campo simples: vale o de menor
 *     `meta_id` / `term_taxonomy_id`;
 *   - Gênero da Peça: título do item publicado da coleção Gênero que ela
 *     referencia — Gênero não publicado vira NULL, sem tirar o espetáculo;
 *   - pessoas (autores/arranjadores da Peça, tradutores/adaptadores da
 *     Montagem): Nome Artístico (título) das Pessoas `publish`, em ordem
 *     alfabética — Pessoa não publicada é omitida, sem tirar o espetáculo;
 *   - links para as fichas: guarda o `post_name` (= Slug ID, o segmento da
 *     URL do item) de Peça/Companhia/Teatro e de cada Pessoa.
 */

namespace TeatroMusicadoSP\Customizations\Presentations\Sync;

use TeatroMusicadoSP\Customizations\References\TainacanIds;
use TeatroMusicadoSP\Customizations\Presentations\Schema\PresentationsSchema;
use TeatroMusicadoSP\Customizations\Presentations\Rendering\PresentationValue;

defined( 'ABSPATH' ) or die( 'No script kiddies please!' );

final class EspetaculoProjector
{
    /**
     * Colunas técnicas de origem gravadas em cada linha (ver
     * `PresentationsSchema::technical_column_definitions()`); entram no hash.
     */
    const SOURCE_KEYS = [ 'espetaculo_id', 'legacy_id', 'montagem_id', 'montagem_legacy_id', 'play_id', 'company_id', 'theater_id', 'play_slug', 'company_slug', 'theater_slug' ];

    /**
     * Separador dos nomes no `GROUP_CONCAT` das colunas de pessoas (caractere de
     * controle que não ocorre em títulos); vira "; " no texto exibido.
     */
    const LIST_SEPARATOR = "\x1F";

    /** Separa o `post_name` do nome de cada Pessoa dentro de um item da lista. */
    const PAIR_SEPARATOR = "\x1E";

    /**
     * Linhas projetadas dos espetáculos pedidos, indexadas por `espetaculo_id`.
     * IDs ausentes do resultado não devem estar na tabela.
     *
     * @param list<int> $espetaculo_ids
     * @return array<int,array<string,mixed>>
     */
    public function project( array $espetaculo_ids ): array {
        global $wpdb;

        $ids = self::clean_ids( $espetaculo_ids );
        if ( ! $ids ) {
            return [];
        }

        $in = implode( ',', $ids );

        $meta = static function ( string $post_alias, int $meta_id ) use ( $wpdb ): string {
            return "(SELECT pm.meta_value FROM {$wpdb->postmeta} pm WHERE pm.post_id = {$post_alias}.ID"
                . " AND pm.meta_key = '{$meta_id}' ORDER BY pm.meta_id ASC LIMIT 1)";
        };

        $term = static function ( string $post_alias, int $taxonomy_id ) use ( $wpdb ): string {
            $taxonomy = TainacanIds::taxonomy( $taxonomy_id );
            return "(SELECT t.name FROM {$wpdb->term_relationships} tr"
                . " JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id"
                . " JOIN {$wpdb->terms} t ON t.term_id = tt.term_id"
                . " WHERE tr.object_id = {$post_alias}.ID AND tt.taxonomy = '{$taxonomy}'"
                . " ORDER BY tt.term_taxonomy_id ASC LIMIT 1)";
        };

        // Título do item publicado da coleção `$collection_id` que `$post_alias`
        // referencia pelo metadado (simples) `$meta_id`; NULL se não houver.
        $related_title = static function ( string $post_alias, int $meta_id, int $collection_id ) use ( $wpdb, $meta ): string {
            $post_type = TainacanIds::item_post_type( $collection_id );
            return "(SELECT rt.post_title FROM {$wpdb->posts} rt"
                . " WHERE rt.ID = CAST({$meta( $post_alias, $meta_id )} AS UNSIGNED)"
                . " AND rt.post_type = '{$post_type}' AND rt.post_status = 'publish')";
        };

        // Pessoas publicadas que `$post_alias` referencia pelo metadado (múltiplo)
        // `$meta_id`, em ordem alfabética: "post_name PAIR_SEPARATOR nome",
        // separadas por LIST_SEPARATOR.
        $people = static function ( string $post_alias, int $meta_id ) use ( $wpdb ): string {
            $pessoas   = TainacanIds::item_post_type( TainacanIds::PESSOA );
            $separator = self::LIST_SEPARATOR;
            $pair      = self::PAIR_SEPARATOR;
            return "(SELECT GROUP_CONCAT(DISTINCT CONCAT(pe.post_name, '{$pair}', pe.post_title) ORDER BY pe.post_title ASC, pe.post_name ASC SEPARATOR '{$separator}')"
                . " FROM {$wpdb->postmeta} pm"
                . " JOIN {$wpdb->posts} pe ON pe.ID = CAST(pm.meta_value AS UNSIGNED)"
                . " AND pe.post_type = '{$pessoas}' AND pe.post_status = 'publish'"
                . " WHERE pm.post_id = {$post_alias}.ID AND pm.meta_key = '{$meta_id}')";
        };

        // JOIN do item publicado que `$from` referencia pelo metadado `$meta_id`.
        $related = static function ( string $alias, string $from, int $meta_id, int $collection_id ) use ( $wpdb, $meta ): string {
            $post_type = TainacanIds::item_post_type( $collection_id );
            return "JOIN {$wpdb->posts} {$alias} ON {$alias}.ID = CAST({$meta( $from, $meta_id )} AS UNSIGNED)"
                . " AND {$alias}.post_type = '{$post_type}' AND {$alias}.post_status = 'publish'";
        };

        $espetaculos = TainacanIds::item_post_type( TainacanIds::ESPETACULOS );

        // Todos os identificadores interpolados vêm de TainacanIds (inteiros) e
        // os IDs pedidos passam por clean_ids(); não há entrada de usuário aqui.
        $sql = "SELECT
                e.ID AS espetaculo_id,
                {$meta( 'e', TainacanIds::META_SLUG_ID )} AS legacy_id,
                mo.ID AS montagem_id,
                {$meta( 'mo', TainacanIds::META_SLUG_ID )} AS montagem_legacy_id,
                pc.ID AS play_id,
                pc.post_name AS play_slug,
                pc.post_title AS playName,
                {$related_title( 'pc', TainacanIds::META_PECA_GENERO, TainacanIds::GENERO )} AS playGenre,
                {$term( 'pc', TainacanIds::TAX_NACIONALIDADE )} AS playNationality,
                {$people( 'pc', TainacanIds::META_PECA_AUTORES_TEXTO )} AS playTextAuthors,
                {$people( 'pc', TainacanIds::META_PECA_AUTORES_MUSICA )} AS playMusicAuthors,
                {$people( 'pc', TainacanIds::META_PECA_ARRANJADORES )} AS playArrangers,
                co.ID AS company_id,
                co.post_name AS company_slug,
                co.post_title AS companyName,
                {$term( 'co', TainacanIds::TAX_NACIONALIDADE )} AS companyNationality,
                te.ID AS theater_id,
                te.post_name AS theater_slug,
                te.post_title AS presentationTheater,
                {$term( 'mo', TainacanIds::TAX_TIPO )} AS presentationKind,
                {$term( 'mo', TainacanIds::TAX_IDIOMA )} AS presentationLanguage,
                {$meta( 'e', TainacanIds::META_ESPETACULO_DATA )} AS presentationDate,
                {$meta( 'e', TainacanIds::META_ESPETACULO_SESSOES )} AS presentationSessionsN,
                {$people( 'mo', TainacanIds::META_MONTAGEM_TRADUTORES )} AS presentationTranslators,
                {$people( 'mo', TainacanIds::META_MONTAGEM_ADAPTADORES )} AS presentationAdapters
            FROM {$wpdb->posts} e
            {$related( 'mo', 'e', TainacanIds::META_ESPETACULO_MONTAGEM, TainacanIds::MONTAGEM )}
            {$related( 'pc', 'mo', TainacanIds::META_MONTAGEM_PECA, TainacanIds::PECA )}
            {$related( 'co', 'mo', TainacanIds::META_MONTAGEM_COMPANHIA, TainacanIds::COMPANHIA )}
            {$related( 'te', 'e', TainacanIds::META_ESPETACULO_TEATRO, TainacanIds::TEATRO )}
            WHERE e.ID IN ({$in})
              AND e.post_type = '{$espetaculos}'
              AND e.post_status = 'publish'";

        // O padrão (1024 bytes) truncaria em silêncio uma lista longa de pessoas.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query( 'SET SESSION group_concat_max_len = 65535' );

        // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
        $raw = $wpdb->get_results( $sql, ARRAY_A );
        if ( '' !== $wpdb->last_error ) {
            throw new \RuntimeException( 'Projeção de espetáculos falhou: ' . $wpdb->last_error );
        }

        $rows = [];
        foreach ( $raw ?: [] as $r ) {
            $row = self::normalize( $r );
            $rows[ $row['espetaculo_id'] ] = $row;
        }

        return $rows;
    }

    /**
     * Converte a linha crua do SQL nos tipos da tabela e calcula o hash.
     *
     * @param array<string,mixed> $r
     * @return array<string,mixed>
     */
    private static function normalize( array $r ): array {
        $row = [
            'espetaculo_id'      => (int) $r['espetaculo_id'],
            'legacy_id'          => self::to_int( $r['legacy_id'] ),
            'montagem_id'        => (int) $r['montagem_id'],
            'montagem_legacy_id' => self::to_int( $r['montagem_legacy_id'] ),
            'play_id'            => (int) $r['play_id'],
            'company_id'         => (int) $r['company_id'],
            'theater_id'         => (int) $r['theater_id'],
            'play_slug'          => self::to_text( $r['play_slug'] ),
            'company_slug'       => self::to_text( $r['company_slug'] ),
            'theater_slug'       => self::to_text( $r['theater_slug'] ),
        ];

        foreach ( PresentationsSchema::columns() as $key => $column ) {
            if ( $column->is_composite() ) {
                continue; // Só de exibição; não existe no banco.
            }

            $value = $r[ $key ] ?? null;

            if ( $column->multi_value ) {
                $people                      = self::to_people( $value );
                $names                       = array_column( $people, 1 );
                $row[ $key ]                 = $names ? implode( '; ', $names ) : null;
                $row[ $column->list_key() ]  = $names ? (string) wp_json_encode( $names, JSON_UNESCAPED_UNICODE ) : null;
                $row[ $column->links_key() ] = $people ? (string) wp_json_encode( $people, JSON_UNESCAPED_UNICODE ) : null;
            } elseif ( $column->acronym ) {
                [ $acronym, $name ]            = PresentationValue::split_acronym( self::to_text( $value ) );
                $row[ $key ]                   = $name;
                $row[ $column->acronym_key() ] = $acronym;
            } elseif ( $column->is_numeric() ) {
                $row[ $key ] = self::to_int( $value );
            } elseif ( $column->is_date() ) {
                $row[ $key ] = self::to_datetime( $value );
            } else {
                $row[ $key ] = self::to_text( $value );
            }
        }

        $row['source_hash'] = self::hash( $row );

        return $row;
    }

    /**
     * Hash do conteúdo (colunas exibidas + IDs de origem + links das Pessoas +
     * siglas),
     * usado pela conferência para detectar linhas divergentes.
     *
     * @param array<string,mixed> $row
     */
    public static function hash( array $row ): string {
        $keys = array_merge(
            self::SOURCE_KEYS,
            PresentationsSchema::keys(),
            array_values( PresentationsSchema::link_columns() ),
            array_values( PresentationsSchema::acronym_columns() )
        );

        $values = [];
        foreach ( $keys as $key ) {
            $values[ $key ] = isset( $row[ $key ] ) ? (string) $row[ $key ] : null;
        }

        return md5( (string) wp_json_encode( $values ) );
    }

    private static function to_text( $value ): ?string {
        if ( null === $value ) {
            return null;
        }
        $value = trim( html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        return '' === $value ? null : $value;
    }

    /**
     * Lista do `GROUP_CONCAT` de pessoas → pares `[post_name, nome]` limpos,
     * sem nome vazio (`post_name` vazio vira '' e a pessoa sai sem link).
     *
     * @return list<array{0:string,1:string}>
     */
    private static function to_people( $value ): array {
        if ( null === $value ) {
            return [];
        }
        $people = [];
        foreach ( explode( self::LIST_SEPARATOR, (string) $value ) as $item ) {
            [ $slug, $name ] = array_pad( explode( self::PAIR_SEPARATOR, $item, 2 ), 2, '' );
            $name            = self::to_text( $name );
            if ( null !== $name ) {
                $people[] = [ (string) self::to_text( $slug ), $name ];
            }
        }
        return $people;
    }

    private static function to_int( $value ): ?int {
        if ( null === $value || '' === trim( (string) $value ) || ! is_numeric( trim( (string) $value ) ) ) {
            return null;
        }
        return (int) trim( (string) $value );
    }

    /**
     * Data do Tainacan (`Y-m-d`) → `Y-m-d 00:00:00`; inválida → NULL.
     */
    private static function to_datetime( $value ): ?string {
        if ( null === $value || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})/', trim( (string) $value ), $m ) ) {
            return null;
        }
        if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
            return null;
        }
        return "{$m[1]}-{$m[2]}-{$m[3]} 00:00:00";
    }

    /**
     * Itens da coleção `$collection_id` (qualquer status) que apontam, pelo
     * metadado de relacionamento `$meta_id`, para algum dos itens
     * `$related_ids` — ex.: montagens de uma peça, espetáculos de uma montagem.
     * Busca no postmeta — não na tabela plana — para achar também espetáculos
     * que hoje estão fora dela (ex.: a peça acabou de ser publicada).
     *
     * @param list<int> $related_ids
     * @return list<int>
     */
    public function items_referencing( int $collection_id, int $meta_id, array $related_ids ): array {
        global $wpdb;

        $ids = self::clean_ids( $related_ids );
        if ( ! $ids ) {
            return [];
        }

        $in        = "'" . implode( "','", $ids ) . "'";
        $post_type = TainacanIds::item_post_type( $collection_id );

        // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
        return array_map( 'intval', $wpdb->get_col(
            "SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm
             JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = '{$post_type}'
             WHERE pm.meta_key = '{$meta_id}' AND pm.meta_value IN ({$in})"
        ) );
    }

    /**
     * Itens (qualquer coleção) vinculados aos termos dados, agrupados por post type.
     *
     * @param list<int> $term_taxonomy_ids
     * @return array<string,list<int>> post_type => IDs
     */
    public function objects_with_terms( array $term_taxonomy_ids ): array {
        global $wpdb;

        $ids = self::clean_ids( $term_taxonomy_ids );
        if ( ! $ids ) {
            return [];
        }

        $in = implode( ',', $ids );

        // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
        $rows = $wpdb->get_results(
            "SELECT DISTINCT p.ID, p.post_type FROM {$wpdb->term_relationships} tr
             JOIN {$wpdb->posts} p ON p.ID = tr.object_id
             WHERE tr.term_taxonomy_id IN ({$in})",
            ARRAY_A
        );

        $by_type = [];
        foreach ( $rows ?: [] as $row ) {
            $by_type[ $row['post_type'] ][] = (int) $row['ID'];
        }
        return $by_type;
    }

    /**
     * Próximo lote de IDs de espetáculos publicados, em ordem crescente.
     *
     * @return list<int>
     */
    public function published_ids_after( int $after_id, int $limit ): array {
        global $wpdb;

        $espetaculos = TainacanIds::item_post_type( TainacanIds::ESPETACULOS );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d",
            $espetaculos,
            $after_id,
            $limit
        ) ) );
    }

    public function published_count(): int {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'",
            TainacanIds::item_post_type( TainacanIds::ESPETACULOS )
        ) );
    }

    /**
     * @param array<mixed> $ids
     * @return list<int>
     */
    public static function clean_ids( array $ids ): array {
        return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
    }
}
