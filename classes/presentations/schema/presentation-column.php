<?php
/**
 * Value object que descreve uma coluna da tabela de apresentações.
 *
 * Reúne, num único lugar, tudo o que o repositório e o front-end precisam saber
 * sobre a coluna: os rótulos de cada contexto (filtros, tabela plana, tabela
 * agrupada), o tipo (para o `CREATE TABLE`,
 * o placeholder do `$wpdb->prepare` e a normalização de valores de filtro), se
 * ela é indexada, se aceita filtro de igualdade e se ganha um `<select>` de
 * valores distintos, além do grupo/ordem que ela ocupa na tabela plana do
 * shortcode.
 */

namespace TeatroMusicadoSP\Customizations\Presentations\Schema;

defined( 'ABSPATH' ) or die( 'No script kiddies please!' );

final class PresentationColumn
{
    const TYPE_STRING = 'string';
    const TYPE_INT    = 'int';
    const TYPE_DATE   = 'date';

    /**
     * `PresentationsSchema::build()::$defs` é aninhado por grupo — `$group` e a
     * posição desta coluna não são valores escolhidos à mão, vêm da própria
     * chave/ordem de `$defs` (chave externa = `$group`, ordem de inserção =
     * ordem de exibição). Não há campo `order` aqui de propósito: a ordem do
     * array PHP já é a fonte da verdade.
     *
     * @param string      $key            Nome da coluna no banco — valor único absoluto: todo
     *                                    lookup de rótulo/grupo em outras classes deve passar por
     *                                    ele (`PresentationsSchema::column( $key )`), nunca duplicar
     *                                    um dos rótulos abaixo como literal.
     * @param string      $filters_label  Rótulo canônico e completo (`PresentationsSchema::labels()`,
     *                                    campos do painel de filtros, `<option>` dos modos de 2
     *                                    níveis, atributos `abbr`/`data-label` das tabelas).
     * @param string      $header_label   Texto do `<th>` da tabela plana (modo "Nenhum"); só faz
     *                                    sentido com o `<th colspan>` do `$group` acima dele.
     * @param string      $grouped_label  Texto do `<th>`/rótulo da tabela agrupada e `<option>` dos
     *                                    modos de 3 níveis.
     * @param string      $group       Rótulo do grupo de cabeçalho da tabela plana (colunas com
     *                                 o mesmo grupo ficam sob um `<th colspan>` comum). Colunas
     *                                 cujo grupo não é compartilhado por nenhuma outra coluna
     *                                 ganham um `<th rowspan="2">` sozinhas, sem linha de
     *                                 `$header_label` abaixo.
     * @param string      $type        self::TYPE_STRING | TYPE_INT | TYPE_DATE.
     * @param bool        $indexed     A coluna tem KEY própria no schema.
     * @param bool        $filterable  A coluna aceita um filtro de igualdade.
     * @param bool        $facetable   A coluna ganha um <select> de valores distintos.
     * @param bool        $searchable  O <select> de filtro ganha busca interna (autocomplete).
     * @param bool        $acronym     Valor vindo de um termo "SIGLA | Nome": a coluna guarda o
     *                                 nome (filtros, busca, ordenação) e a coluna oculta
     *                                 `acronym_key()` a sigla. Nas tabelas de resultado (plana e
     *                                 agrupada) exibe só a sigla (ver `PresentationValue::acronym()`).
     *                                 Não afeta o painel de filtros.
     * @param string|null $combined_label Rótulo do valor combinado na tabela agrupada: o ano
     *                                    extraído de `presentationDate` ("Ano") e a soma de
     *                                    sessões da faixa ("Total").
     * @param string|null $count_label    Texto exato da contagem da faixa de 1º nível quando a
     *                                    coluna é o 2º nível de um modo (ex.: "Nº Peças").
     * @param bool        $multi_value Lista de valores (ex.: autores de uma peça). A coluna guarda
     *                                 o texto exibido ("A; B"), e a coluna oculta `list_key()`
     *                                 guarda a mesma lista em JSON, usada pelo filtro
     *                                 (`JSON_CONTAINS`) e pelos valores distintos (`JSON_TABLE`).
     *                                 Fica fora da busca livre (`text_search_keys()`). A coluna
     *                                 oculta `links_key()` guarda os links das fichas.
     * @param array<string,string> $composite_of Coluna composta (virtual): `coluna multi_value =>
     *                                 sigla`, na ordem de exibição. Não existe no banco nem
     *                                 nos filtros/busca — só junta as colunas de pessoas numa
     *                                 célula "Sigla: Nome, Nome; Sigla: Nome" (ver
     *                                 `PresentationValue::composite_html()`).
     */
    public function __construct(
        public string $key,
        public string $filters_label,
        public string $header_label,
        public string $grouped_label,
        public string $group,
        public string $type = self::TYPE_STRING,
        public bool $indexed = false,
        public bool $filterable = false,
        public bool $facetable = false,
        public bool $searchable = false,
        public bool $acronym = false,
        public ?string $combined_label = null,
        public ?string $count_label = null,
        public bool $multi_value = false,
        public array $composite_of = []
    ) {}

    /**
     * Coluna virtual, só de exibição (ver `$composite_of`)?
     */
    public function is_composite(): bool {
        return [] !== $this->composite_of;
    }

    public function is_numeric(): bool {
        return self::TYPE_INT === $this->type;
    }

    public function is_date(): bool {
        return self::TYPE_DATE === $this->type;
    }

    /**
     * Definição da coluna para o `CREATE TABLE` — deve continuar byte a byte
     * igual ao que o loop original de PresentationsRepository gerava.
     */
    public function sql_definition(): string {
        if ( $this->is_numeric() ) {
            return "`{$this->key}` INT NULL";
        }
        if ( $this->is_date() ) {
            return "`{$this->key}` DATETIME NULL";
        }
        if ( $this->multi_value ) {
            return "`{$this->key}` TEXT NULL";
        }
        return "`{$this->key}` VARCHAR(255) NULL";
    }

    /**
     * Coluna oculta com a lista JSON de uma coluna `multi_value`.
     */
    public function list_key(): string {
        return "{$this->key}_list";
    }

    public function list_sql_definition(): string {
        return "`{$this->list_key()}` JSON NULL";
    }

    /**
     * Coluna oculta de uma coluna `multi_value` com os links para as fichas das
     * Pessoas: JSON `[[post_name, nome], ...]`, na ordem do texto exibido.
     */
    public function links_key(): string {
        return "{$this->key}_links";
    }

    public function links_sql_definition(): string {
        return "`{$this->links_key()}` JSON NULL";
    }

    /**
     * Coluna oculta de uma coluna `acronym` com a sigla do termo (o texto antes
     * de " | "); NULL quando o termo não tem sigla.
     */
    public function acronym_key(): string {
        return "{$this->key}_acronym";
    }

    public function acronym_sql_definition(): string {
        return "`{$this->acronym_key()}` VARCHAR(50) NULL";
    }

    /**
     * Placeholder do `$wpdb->prepare` para valores desta coluna.
     */
    public function placeholder(): string {
        return $this->is_numeric() ? '%d' : '%s';
    }

    /**
     * Normaliza um valor cru vindo da request para comparação/armazenamento.
     *
     * @param mixed $raw
     * @return int|string
     */
    public function normalize_filter_value( $raw ) {
        if ( $this->is_numeric() ) {
            return absint( $raw );
        }
        return sanitize_text_field( (string) $raw );
    }
}
