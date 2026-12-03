<template>
    <component
        :is="resolvedTemplate"
        v-bind="$props" />
</template>

<script>
import SettingsTemplate from './settings-template.vue';
import { collectionId as tainacanCollectionId } from '../tainacan-ids.js';

/*
 * View mode "Peça" (play-viewmode): mesma estrutura do view mode de Pessoa
 * (person-template.vue), um roteador que escolhe o template pela coleção
 * relacionada. Numa ficha de Peça, o único grupo de "Itens relacionados a
 * este" é Montagens (Relacionamento Montagem → Peça), renderizado por
 * SettingsTemplate: um accordion por Companhia. IDs vêm da referência única
 * do plugin (classes/references/tainacan-ids.php).
 */

export default {
    name: 'PlayViewMode',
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
            noComponent: "Nenhum componente encontrado!",
        }
    },
    computed: {
        /*
         * Tainacan monta uma instância Vue independente por coleção
         * relacionada, então a prop collectionId identifica de qual coleção
         * relacionada este grupo é.
         */
        resolvedTemplate() {
            if (Number(this.collectionId) === tainacanCollectionId('montagem'))
                return SettingsTemplate;

            return this.noComponent;
        }
    }
}
</script>
