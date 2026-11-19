<?php
/**
 * Traduz uma busca livre + um `PresentationFilters` em um trecho de SQL `WHERE`
 * (sem a palavra `WHERE`) e a lista de parâmetros para o `$wpdb->prepare()`.
 *
 * Os nomes de coluna vêm sempre da whitelist do `PresentationsSchema`; os
 * valores entram sempre como placeholders (`%s`/`%d`) — nunca interpolados.
 *
 * Cada coluna filtrada vira `\`col\` IN (%s, %s, ...)` — múltiplos valores numa
 * mesma coluna são combinados em OR; colunas diferentes continuam em AND.
 * Colunas `multi_value` (pessoas) testam a lista JSON oculta com um
 * `JSON_CONTAINS` por valor pedido — também OR entre os valores. Portável:
 * MySQL 5.7+/8 (local) e MariaDB 10.2+ (produção, 11.8). Não usar
 * `CAST(... AS JSON)` nem `MEMBER OF`, que o MariaDB não tem. A busca livre não
 * varre essas colunas (ver `PresentationsSchema::text_search_keys()`). O
 * intervalo de datas de `PresentationFilters` (`date_from`/`date_to`) vira
 * `\`presentationDate\` >= %s` / `<= %s`, também em AND com o resto.
 */

namespace TeatroMusicadoSP\Customizations\Presentations\Filters;

use TeatroMusicadoSP\Customizations\Presentations\Schema\PresentationsSchema;

defined( 'ABSPATH' ) or die( 'No script kiddies please!' );

final class PresentationFilterClause
{
    /** @var \wpdb */
    private $wpdb;

    public function __construct( \wpdb $wpdb ) {
        $this->wpdb = $wpdb;
    }

    /**
     * @return array{sql:string,params:list<mixed>} `sql` não tem `WHERE` inicial.
     */
    public function build( PresentationFilters $filters, string $search ): array {
        $clauses = [];
        $params  = [];

        $search = trim( $search );
        if ( '' !== $search ) {
            $like = '%' . $this->wpdb->esc_like( $search ) . '%';
            $sub  = [];
            foreach ( PresentationsSchema::text_search_keys() as $column ) {
                $sub[]    = "`{$column}` LIKE %s";
                $params[] = $like;
            }
            $clauses[] = '(' . implode( ' OR ', $sub ) . ')';
        }

        foreach ( $filters->values() as $column => $values ) {
            $schema_column = PresentationsSchema::column( (string) $column );
            if ( null === $schema_column || ! $schema_column->facetable || ! $values ) {
                continue;
            }
            if ( $schema_column->multi_value ) {
                $list = $schema_column->list_key();
                $sub  = [];
                foreach ( $values as $value ) {
                    $sub[] = "JSON_CONTAINS(`{$list}`, %s)";
                    // Mesmos flags da lista gravada (EspetaculoProjector::normalize()),
                    // para o MariaDB comparar os mesmos bytes (sem "é" de um
                    // lado e "é" do outro).
                    $params[] = (string) wp_json_encode( (string) $value, JSON_UNESCAPED_UNICODE );
                }
                $clauses[] = '(' . implode( ' OR ', $sub ) . ')';
                continue;
            }
            $placeholders = implode( ', ', array_fill( 0, count( $values ), $schema_column->placeholder() ) );
            $clauses[]    = "`{$column}` IN ({$placeholders})";
            foreach ( $values as $value ) {
                $params[] = $schema_column->is_numeric() ? (int) $value : (string) $value;
            }
        }

        $date_column = PresentationFilters::DATE_COLUMN;
        if ( null !== $filters->date_from() ) {
            $clauses[] = "`{$date_column}` >= %s";
            $params[]  = $filters->date_from() . ' 00:00:00';
        }
        if ( null !== $filters->date_to() ) {
            $clauses[] = "`{$date_column}` <= %s";
            $params[]  = $filters->date_to() . ' 23:59:59';
        }

        return [
            'sql'    => $clauses ? implode( ' AND ', $clauses ) : '',
            'params' => $params,
        ];
    }
}
