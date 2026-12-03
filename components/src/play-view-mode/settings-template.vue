<template>
    <div class="professional-history-wrapper settings-history-wrapper">

        <!-- SKELETON LOADING -->
        <div
            v-if="isLoading"
            class="professional-history professional-history--loading">
            <span
                class="sr-only"
                role="status">
                Carregando conteúdo…
            </span>
            <div class="professional-history__header">
                <div class="skeleton-bar skeleton-bar--eyebrow" />
                <div class="skeleton-bar skeleton-bar--title" />
            </div>
            <div class="company-accordion">
                <div
                    v-for="skeletonIndex in 4"
                    :key="skeletonIndex"
                    class="company-accordion__item company-accordion__item--skeleton">
                    <div class="skeleton-bar skeleton-bar--trigger" />
                </div>
            </div>
        </div>

        <p
            v-else-if="settingCount == 0"
            class="professional-history__empty has-text-grey is-italic">
            {{ $i18n.get('label_no_items_found') }}
        </p>

        <!-- ACCORDION VIEW MODE: companhia > montagens (idioma, tipo) -->
        <section
            v-else
            class="professional-history settings-history">
            <header class="professional-history__header">
                <h2 class="professional-history__title">Montagens da peça em São Paulo</h2>
                <p class="professional-history__summary">{{ collectionSummaryLabel }}</p>
            </header>

            <div class="company-accordion">
                <section
                    v-for="company in companyAccordionItems"
                    :key="company.key"
                    class="company-accordion__item">
                    <h3 class="company-accordion__heading">
                        <button
                            :id="company.headerId"
                            type="button"
                            class="company-accordion__trigger"
                            :aria-expanded="activeCompanyGroupKey === company.key"
                            :aria-controls="company.panelId"
                            @click="toggleCompanyGroup(company.key)">
                            <span class="company-accordion__label">{{ company.label }}</span>
                            <span
                                v-if="company.link"
                                class="company-accordion__link"
                                v-html="company.link" />
                            <span class="company-accordion__summary">
                                <span class="company-accordion__count">  |  {{ getSettingCountLabel(company.settings.length) }}</span>
                            </span>
                            <span
                                class="company-accordion__icon"
                                aria-hidden="true" />
                        </button>
                    </h3>
                    <div
                        v-show="activeCompanyGroupKey === company.key"
                        :id="company.panelId"
                        class="company-accordion__panel"
                        role="region"
                        :aria-expanded="activeCompanyGroupKey === company.key"
                        :aria-labelledby="company.headerId">
                        <ul
                            class="setting-list"
                            role="list">
                            <li
                                v-for="setting in company.settings"
                                :key="setting.key"
                                class="setting-list__item"
                                :data-tainacan-item-id="setting.item.id">

                                <!-- JS-side hook for extra content -->
                                <div
                                    v-if="hasBeforeHook()"
                                    class="setting-list__hook faceted-search-hook-item-before"
                                    v-html="getBeforeHook(setting.item)" />

                                <dl class="setting-list__details">
                                    <div
                                        v-for="detail in setting.details"
                                        :key="detail.key"
                                        class="setting-list__detail">
                                        <dt class="setting-list__label">{{ detail.label }}</dt>
                                        <dd
                                            class="setting-list__value"
                                            :class="{ 'setting-list__value--empty': !detail.value }">{{ detail.value || 'não informado' }}</dd>
                                    </div>
                                </dl>

                                <!-- JS-side hook for extra content -->
                                <div
                                    v-if="hasAfterHook()"
                                    class="setting-list__hook faceted-search-hook-item-after"
                                    v-html="getAfterHook(setting.item)" />
                            </li>
                        </ul>
                    </div>
                </section>
            </div>
        </section>
    </div>
</template>

<script>
import {
    collectionId as tainacanCollectionId,
    metadatumId
} from '../tainacan-ids.js';

/*
 * Montagens de uma Peça, agrupadas por Companhia (1º nível do accordion), com
 * Idioma e Tipo de Espetáculo de cada Montagem dentro do painel. Reaproveita
 * o markup/classes do accordion de members-template.vue (estilos em
 * components/css/_template-members.css); só a lista interna tem CSS próprio
 * (_template-settings.css).
 *
 * Os metadados (Companhia, Idioma, Tipo) são localizados pelo id, vindo da
 * referência única do plugin (classes/references/tainacan-ids.php). Só
 * chegam em displayedMetadata se estiverem com display = yes na coleção
 * Montagens.
 */

const NO_COMPANY_KEY = 'sem-companhia';
const NO_COMPANY_LABEL = 'Companhia não informada';

export default {
    name: 'SettingsTemplate',
    data() {
        return {
            activeCompanyGroupKey: null,
        }
    },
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
    computed: {
        companyColumn() {
            return this.findColumnById(metadatumId('montagemCompanhia'))
                || (this.displayedMetadata || []).find(column => this.isRelationshipTo(column, 'companhia'))
                || false;
        },
        languageColumn() {
            return this.findColumnById(metadatumId('montagemIdioma'));
        },
        kindColumn() {
            return this.findColumnById(metadatumId('montagemTipo'));
        },
        /*
         * Colunas exibidas em cada linha, na ordem: Idioma, Tipo de
         * Espetáculo. Uma coluna ausente (display = no) é omitida.
         */
        detailColumns() {
            return [
                { key: 'idioma', column: this.languageColumn, fallbackLabel: 'Idioma' },
                { key: 'tipo', column: this.kindColumn, fallbackLabel: 'Tipo de Espetáculo' }
            ].filter(detail => detail.column);
        },
        settingCount() {
            return (this.items || []).length;
        },
        groupedItemsByCompany() {
            const groups = [];
            const groupsByKey = {};

            (this.items || []).forEach(item => {
                const company = this.getCompany(item);

                if (!groupsByKey[company.key]) {
                    groupsByKey[company.key] = {
                        key: company.key,
                        label: company.label,
                        link: company.link,
                        items: []
                    };
                    groups.push(groupsByKey[company.key]);
                }

                groupsByKey[company.key].items.push(item);
            });

            // Alfabética pelo nome; "Companhia não informada" por último.
            return groups.sort((firstGroup, secondGroup) => {
                if (firstGroup.key === NO_COMPANY_KEY)
                    return 1;
                if (secondGroup.key === NO_COMPANY_KEY)
                    return -1;

                return this.compareAlphabetically(firstGroup.label, secondGroup.label);
            });
        },
        companyCount() {
            return this.groupedItemsByCompany.filter(group => group.key !== NO_COMPANY_KEY).length;
        },
        collectionSummaryLabel() {
            const companyLabel = this.companyCount == 1 ? '1 companhia' : this.companyCount + ' companhias';
            return companyLabel + ' · ' + this.getSettingCountLabel(this.settingCount);
        },
        /*
         * Cada grupo com os valores prontos para o template: ids do accordion
         * e, por Montagem, os detalhes (Idioma, Tipo) já sem a sigla,
         * ordenados por Idioma e depois Tipo.
         */
        companyAccordionItems() {
            return this.groupedItemsByCompany.map(group => {
                const settings = group.items
                    .map((item, index) => ({
                        item,
                        key: 'setting-' + (item.id != undefined ? item.id : group.key + '-' + index),
                        details: this.detailColumns.map(detail => ({
                            key: detail.key,
                            label: detail.column.name || detail.fallbackLabel,
                            value: this.getTermNames(this.getColumnMetadata(item, detail.column))
                        }))
                    }))
                    .sort((firstSetting, secondSetting) => {
                        for (let index = 0; index < firstSetting.details.length; index++) {
                            const firstValue = firstSetting.details[index].value;
                            const secondValue = secondSetting.details[index].value;

                            // Valor não informado vai para o fim.
                            if (!firstValue !== !secondValue)
                                return firstValue ? -1 : 1;

                            const comparison = this.compareAlphabetically(firstValue, secondValue);
                            if (comparison !== 0)
                                return comparison;
                        }
                        return 0;
                    });

                return {
                    key: group.key,
                    label: group.label,
                    link: group.link,
                    settings,
                    headerId: this.getAccordionHeaderId(group.key),
                    panelId: this.getAccordionPanelId(group.key)
                };
            });
        }
    },
    watch: {
        groupedItemsByCompany: {
            immediate: true,
            handler(groups) {
                if (!groups || !groups.length) {
                    this.activeCompanyGroupKey = null;
                    return;
                }

                if (groups.some(group => group.key == this.activeCompanyGroupKey))
                    return;

                this.activeCompanyGroupKey = (groups.length <= 4) ? groups[0].key : null;
            }
        }
    },
    methods: {
        hasBeforeHook() {
            if (typeof wp !== 'undefined' && wp.hooks !== undefined)
                return wp.hooks.hasFilter(`tainacan_faceted_search_item_before`) || wp.hooks.hasFilter(`tainacan_faceted_search_collection_${this.collectionId}_item_before`);

            return false;
        },
        hasAfterHook() {
            if (typeof wp !== 'undefined' && wp.hooks !== undefined)
                return wp.hooks.hasFilter(`tainacan_faceted_search_collection_item_after`) || wp.hooks.hasFilter(`tainacan_faceted_search_collection_${this.collectionId}_item_after`);

            return false;
        },
        getBeforeHook(item) {
            if (typeof wp !== 'undefined' && wp.hooks !== undefined)
                return wp.hooks.applyFilters(`tainacan_faceted_search_collection_${this.collectionId}_item_before`, wp.hooks.applyFilters(`tainacan_faceted_search_item_before`, '', item), item);

            return '';
        },
        getAfterHook(item) {
            if (typeof wp !== 'undefined' && wp.hooks !== undefined)
                return wp.hooks.applyFilters(`tainacan_faceted_search_collection_${this.collectionId}_item_after`, wp.hooks.applyFilters(`tainacan_faceted_search_item_after`, '', item), item);

            return '';
        },
        toggleCompanyGroup(groupKey) {
            this.activeCompanyGroupKey = this.activeCompanyGroupKey == groupKey ? null : groupKey;
        },
        getAccordionHeaderId(groupKey) {
            return (this.containerId || 'settings-history') + '-company-header-' + groupKey;
        },
        getAccordionPanelId(groupKey) {
            return (this.containerId || 'settings-history') + '-company-panel-' + groupKey;
        },
        getSettingCountLabel(count) {
            return count == 1 ? '1 montagem' : count + ' montagens';
        },
        findColumnById(id) {
            if (!id)
                return false;

            return (this.displayedMetadata || []).find(column => column && Number(column.id) === id) || false;
        },
        /*
         * Coluna de Relacionamento cuja coleção de destino é a da chave dada
         * (mesma regra de conception-template.vue).
         */
        isRelationshipTo(column, collectionKey) {
            if (!column || !column.metadata_type_object || column.metadata_type_object.primitive_type != 'item')
                return false;

            const options = column.metadata_type_options || column.metadata_type_object.options || {};
            return Number(options.collection_id) === tainacanCollectionId(collectionKey);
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
        /*
         * Companhia da Montagem: chave = id do item Companhia (value), nome
         * = value_as_string e link = value_as_html (o CSS troca o texto do
         * link por "ver companhia").
         */
        getCompany(item) {
            const metadata = this.getColumnMetadata(item, this.companyColumn);
            const rawValue = metadata ? (Array.isArray(metadata.value) ? metadata.value[0] : metadata.value) : '';
            const companyId = rawValue != undefined && rawValue !== '' && typeof rawValue != 'object' ? String(rawValue) : '';
            const label = metadata && metadata.value_as_string ? this.decodeHtml(metadata.value_as_string) : '';

            if (!companyId && !label)
                return { key: NO_COMPANY_KEY, label: NO_COMPANY_LABEL, link: '' };

            return {
                key: companyId ? 'companhia-' + companyId : 'companhia-' + this.slugify(label),
                label: label || NO_COMPANY_LABEL,
                link: metadata.value_as_html || ''
            };
        },
        /*
         * Nomes dos termos de um metadado de Taxonomia (Idioma, Tipo). Os
         * termos se chamam "SIGLA | Nome" (ex.: "IT | Italiano"); exibe só o
         * nome, mesma regra de PresentationValue::split_acronym() (1º " | ").
         * O name vem HTML-encoded do Tainacan (ex.: "P&amp;T | Palco e Tela").
         */
        getTermNames(metadata) {
            if (!metadata)
                return '';

            let terms = metadata.value;
            if (terms == undefined || terms === '' || terms === false)
                return '';
            if (!Array.isArray(terms))
                terms = [terms];

            const names = terms
                .map(term => (term && typeof term == 'object') ? term.name : '')
                .filter(name => name);

            // Sem objetos de termo no value: usa o value_as_string inteiro.
            if (!names.length && metadata.value_as_string)
                names.push(metadata.value_as_string);

            return names
                .map(name => this.stripAcronym(this.decodeHtml(name)))
                .filter(name => name !== '')
                .join(', ');
        },
        stripAcronym(name) {
            const separatorIndex = name.indexOf(' | ');

            if (separatorIndex < 0)
                return name.trim();

            const termName = name.slice(separatorIndex + 3).trim();
            return termName !== '' ? termName : name.trim();
        },
        /*
         * Decodifica entidades HTML sem executar nada (DOMParser não roda
         * scripts nem carrega recursos do documento gerado).
         */
        decodeHtml(value) {
            const text = (value || '').toString();

            if (typeof DOMParser == 'undefined' || text.indexOf('&') < 0)
                return text.trim();

            const parsedDocument = new DOMParser().parseFromString(text, 'text/html');
            return (parsedDocument.documentElement.textContent || '').trim();
        },
        slugify(value) {
            let normalized = (value || '').toString().trim().toLowerCase();

            if (typeof normalized.normalize == 'function')
                normalized = normalized.normalize('NFD').replace(new RegExp('[\\u0300-\\u036f]', 'g'), '');

            return normalized.replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
        },
        compareAlphabetically(firstText, secondText) {
            return (firstText || '').localeCompare(secondText || '', 'pt-BR', { sensitivity: 'base' });
        }
    }
}
</script>
