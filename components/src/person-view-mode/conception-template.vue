<template>
    <div class="conception-wrapper">

        <!-- SKELETON LOADING -->
        <div
            v-if="isLoading"
            class="conception-list conception-list--loading">
            <span
                class="sr-only"
                role="status">
                Carregando conteúdo…
            </span>
            <div
                v-for="skeletonIndex in 4"
                :key="skeletonIndex"
                class="conception-list__item conception-list__item--skeleton">
                <div class="skeleton-bar skeleton-bar--title" />
            </div>
        </div>

        <p
            v-else-if="!items || !items.length"
            class="conception-list__empty has-text-grey is-italic">
            {{ $i18n.get('label_no_items_found') }}
        </p>

        <!-- ACCORDION VIEW MODE -->
        <section
            v-else
            class="conception-accordion">
            <h3 class="conception-accordion__heading">
                <button
                    :id="accordionHeaderId"
                    type="button"
                    class="conception-accordion__trigger"
                    :aria-expanded="isExpanded"
                    :aria-controls="accordionPanelId"
                    @click="toggleGroup">
                    <span
                        v-if="relatedMetadataLabel"
                        class="conception-accordion__label"
                        v-html="relatedMetadataLabel" />
                    <span class="conception-accordion__count">  |  {{ itemsCountLabel }}</span>
                    <span
                        class="conception-accordion__icon"
                        aria-hidden="true" />
                </button>
            </h3>
            <div
                v-show="isExpanded"
                :id="accordionPanelId"
                class="conception-accordion__panel"
                role="region"
                :aria-expanded="isExpanded"
                :aria-labelledby="accordionHeaderId">
                <ul
                    class="conception-list"
                    role="list">
                    <li
                        v-for="(item, index) in sortedItems"
                        :key="item.id != undefined ? item.id : index"
                        class="conception-list__item"
                        :data-tainacan-item-id="item.id">
                        <a
                            v-if="item.url && !titleHasOwnLinks"
                            :href="item.url"
                            class="conception-list__title"
                            v-html="getItemTitleHtml(item)" />
                        <span
                            v-else
                            class="conception-list__title"
                            v-html="getItemTitleHtml(item)" />
                    </li>
                </ul>
            </div>
        </section>
    </div>
</template>

<script>
import { collectionId as tainacanCollectionId, itemSlugFromUrl } from '../tainacan-ids.js';

/*
 * Peça e Montagens: mesmas coleções usadas em person-template.vue
 * para decidir que ambas as coleções renderizam ConceptionTemplate (Peça pelos
 * campos Autoria do Texto/da Música e Arranjadores; Montagens por Tradutores e
 * Adaptadores — de uma Montagem, a lista mostra a Peça montada). O Tainacan
 * (Theme_Helper::get_tainacan_related_items_list()) gera um .wp-block-group e
 * um <h3> por coleção relacionada, sem nenhum filtro para unir grupos de
 * coleções diferentes sob um título comum. Por isso o título é inserido aqui,
 * uma única vez, antes do primeiro desses grupos a montar (ver
 * insertSharedConceptionTitle) — sem mexer nos grupos/headings originais.
 */
const SHARED_GROUP_TITLE = 'Peças de cujas concepção participou';

export default {
    name: 'ConceptionTemplate',
    props: {
        collectionId: [String, Number],
        termId: [String, Number],
        displayedMetadata: Array,
        shouldHideItemsThumbnail: Boolean,
        items: {
            type: Array,
            default: () => [],
            required: true
        },
        isLoading: Boolean,
        totalItems: Number,
        enabledViewModes: Array,
        containerId: String,
    },
    data() {
        return {
            /*
             * Tainacan (Theme_Helper::get_tainacan_related_items_list())
             * escreve o id do metadado de Relacionamento que originou este
             * grupo no atributo data-related-metadata-id do wp-block-group
             * que envolve o ponto de montagem deste componente. É a fonte
             * confiável de "qual campo relacionou este grupo de itens" —
             * não chega como prop, então é lida direto do DOM depois do
             * mount. Repositories\Items::fetch_related_items() monta um
             * grupo por metadado de Relacionamento, então todo o conjunto de
             * items desta instância pertence sempre ao mesmo campo.
             */
            relatedMetadataId: null,
            /*
             * Nome do metadado de Relacionamento do grupo, lido do
             * <p class="related-items-metadata-label"> que o Tainacan escreve
             * no mesmo wp-block-group. Necessário porque o campo que liga o
             * grupo à Pessoa (ex.: Tradutores) em geral NÃO está entre os
             * displayedMetadata (só vêm os metadados com display = yes).
             */
            groupMetadataLabel: '',
            isExpanded: false
        }
    },
    mounted() {
        const relatedItemsGroupElement = this.$el && typeof this.$el.closest == 'function'
            ? this.$el.closest('[data-related-metadata-id]')
            : null;

        if (relatedItemsGroupElement) {
            this.relatedMetadataId = relatedItemsGroupElement.getAttribute('data-related-metadata-id');

            const metadataLabelElement = relatedItemsGroupElement.querySelector('.related-items-metadata-label');
            if (metadataLabelElement)
                this.groupMetadataLabel = (metadataLabelElement.textContent || '').trim();

            // Marca o grupo para o CSS (_template-conception.css), sem
            // depender do ID da coleção no seletor.
            relatedItemsGroupElement.classList.add('conception-related-group');
        }

        this.insertSharedConceptionTitle(relatedItemsGroupElement);
    },
    computed: {
        /*
         * Na página de uma Pessoa, a URL carrega o slug dela
         * (.../pessoa/{slug}/). Usado apenas como fallback, caso
         * relatedMetadataId não esteja disponível, para identificar qual das
         * colunas de relacionamento da peça de fato liga os items desta
         * lista a esta pessoa (ex: "Tradutor" ou "Arranjador").
         */
        currentPersonSlug() {
            if (typeof window == 'undefined' || !window.location || !window.location.pathname)
                return '';

            return itemSlugFromUrl('pessoa', window.location.pathname);
        },
        /*
         * Só os Relacionamentos que apontam para Pessoa: numa Montagem, Peça
         * e Companhia também são Relacionamentos exibidos, mas não são o
         * campo que ligou o item à Pessoa.
         */
        relationshipColumns() {
            return (this.displayedMetadata || []).filter(column => this.isRelationshipTo(column, 'pessoa'));
        },
        /*
         * Coluna com o título da peça: o metadado "Título da Peça", se
         * exibido, ou — numa Montagem — o Relacionamento → Peça (já vem com
         * o link para a ficha da Peça). Sem nenhum dos dois, o título do
         * próprio item.
         */
        titleColumn() {
            return this.findColumnByPattern(this.displayedMetadata, /titulo.*pec/i)
                || (this.displayedMetadata || []).find(column => this.isRelationshipTo(column, 'peca'))
                || false;
        },
        titleHasOwnLinks() {
            return this.isRelationshipTo(this.titleColumn, 'peca');
        },
        /*
         * Campo de relacionamento único desta lista (mesmo campo para todos
         * os items, ver nota em relatedMetadataId).
         */
        relationshipColumn() {
            const relationshipColumns = this.relationshipColumns;

            if (!relationshipColumns.length)
                return false;

            if (this.relatedMetadataId != undefined && this.relatedMetadataId !== '') {
                const groupColumn = relationshipColumns.find(column => column && column.id != undefined && String(column.id) == String(this.relatedMetadataId));

                if (groupColumn)
                    return groupColumn;
            }

            if (this.currentPersonSlug) {
                const matchingColumn = relationshipColumns.find(column => (this.items || []).some(item => {
                    const metadata = this.getColumnMetadata(item, column);
                    return metadata && metadata.value_as_html && this.getPersonHtmlSlugs(metadata.value_as_html).includes(this.currentPersonSlug);
                }));

                if (matchingColumn)
                    return matchingColumn;
            }

            return relationshipColumns[0];
        },
        relatedMetadataLabel() {
            const column = this.relationshipColumn;

            if (column && this.relatedMetadataId && String(column.id) == String(this.relatedMetadataId))
                return column.name;

            return this.groupMetadataLabel || (column ? column.name : '');
        },
        accordionHeaderId() {
            return (this.containerId || 'conception') + '-accordion-header';
        },
        accordionPanelId() {
            return (this.containerId || 'conception') + '-accordion-panel';
        },
        itemsCountLabel() {
            const count = this.sortedItems.length;
            return count == 1 ? '1 peça' : count + ' peças';
        },
        /*
         * Ordenados pelo título e sem repetição: várias Montagens da mesma
         * Peça (ex.: a mesma tradução remontada) aparecem uma vez só.
         */
        sortedItems() {
            const seenTitles = {};

            return (this.items || [])
                .filter(item => {
                    const titleKey = this.normalizeForMatch(this.stripHtml(this.getItemTitleHtml(item)));

                    if (titleKey === '')
                        return true;

                    if (seenTitles[titleKey])
                        return false;

                    seenTitles[titleKey] = true;
                    return true;
                })
                .sort((firstItem, secondItem) => this.compareAlphabetically(
                    this.stripHtml(this.getItemTitleHtml(firstItem)),
                    this.stripHtml(this.getItemTitleHtml(secondItem))
                ));
        }
    },
    methods: {
        toggleGroup() {
            this.isExpanded = !this.isExpanded;
        },
        /*
         * Peças e Montagens chegam como .wp-block-group irmãos (um por campo),
         * renderizados pelo Tainacan (ver comentário no topo do arquivo).
         * Em vez de reagrupá-los, apenas insere um único título comum antes
         * do primeiro desses grupos a montar. Cada instância de
         * ConceptionTemplate chama isto no seu próprio mount, em qualquer
         * ordem, mas só a primeira encontra a lista sem o título e o insere.
         */
        insertSharedConceptionTitle(groupElement) {
            const collectionId = Number(this.collectionId);

            if (!groupElement || (collectionId !== tainacanCollectionId('peca') && collectionId !== tainacanCollectionId('montagem')))
                return;

            const relatedItemsList = groupElement.closest('[data-module="related-items-list"]');

            if (!relatedItemsList || relatedItemsList.querySelector('.conception-shared-group-title'))
                return;

            const heading = document.createElement('h2');
            heading.className = 'related-items-collection-name conception-shared-group-title';
            heading.textContent = SHARED_GROUP_TITLE;

            relatedItemsList.insertBefore(heading, groupElement);
        },
        normalizeForMatch(value) {
            let normalized = (value || '').toString().trim().toLowerCase();

            if (typeof normalized.normalize == 'function')
                normalized = normalized.normalize('NFD').replace(new RegExp('[\\u0300-\\u036f]', 'g'), '');

            return normalized;
        },
        /*
         * Coluna de Relacionamento cuja coleção de destino é a da chave dada
         * (ver tainacan-ids.js), lida das opções do metadado.
         */
        isRelationshipTo(column, collectionKey) {
            if (!column || !column.metadata_type_object || column.metadata_type_object.primitive_type != 'item')
                return false;

            const options = column.metadata_type_options || column.metadata_type_object.options || {};
            return Number(options.collection_id) === tainacanCollectionId(collectionKey);
        },
        findColumnByPattern(columns, pattern) {
            return (columns || []).find(column => {
                const name = column && column.name ? this.normalizeForMatch(column.name) : '';
                const slug = column && column.slug ? this.normalizeForMatch(column.slug) : '';
                return pattern.test(name) || pattern.test(slug);
            }) || false;
        },
        /*
         * Extrai, dos links dentro do value_as_html de um metadado de
         * Relacionamento, os slugs de Pessoa referenciados (mesma lógica de
         * members-template.vue), para achar qual campo de relacionamento da
         * peça aponta para a pessoa da página atual.
         */
        getPersonHtmlSlugs(personHtml) {
            if (!personHtml || typeof document == 'undefined')
                return [];

            const container = document.createElement('div');
            container.innerHTML = personHtml;

            return Array.from(container.querySelectorAll('a[href]'))
                .map(anchor => itemSlugFromUrl('pessoa', anchor.getAttribute('href') || ''))
                .filter(slug => slug !== '');
        },
        getItemTitleHtml(item) {
            return this.getMetadataValueAsHtml(item, this.titleColumn) || (item && item.title ? item.title : '');
        },
        getColumnMetadata(item, column) {
            if (!item || !item.metadata || !column)
                return false;

            const possibleKeys = [
                column.slug,
                column.metadatum,
                column.id
            ].filter(possibleKey => possibleKey != undefined && possibleKey !== '');

            for (let index = 0; index < possibleKeys.length; index++) {
                const possibleKey = possibleKeys[index];

                if (item.metadata[possibleKey] != undefined)
                    return item.metadata[possibleKey];
            }

            return false;
        },
        getMetadataValueAsHtml(item, column) {
            const metadata = this.getColumnMetadata(item, column);

            if (!metadata)
                return '';

            if (metadata.value_as_html)
                return metadata.value_as_html;

            if (metadata.value_as_string)
                return metadata.value_as_string;

            return '';
        },
        compareAlphabetically(firstText, secondText) {
            return (firstText || '').localeCompare(secondText || '', 'pt-BR', { sensitivity: 'base' });
        },
        stripHtml(html) {
            if (!html)
                return '';

            if (typeof document == 'undefined')
                return html.toString().replace(/<[^>]*>/g, '').trim();

            const temporaryElement = document.createElement('div');
            temporaryElement.innerHTML = html;

            return (temporaryElement.textContent || temporaryElement.innerText || '').trim();
        }
    }
}
</script>
