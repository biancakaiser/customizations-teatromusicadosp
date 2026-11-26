// IDs de coleções/metadados do Tainacan, vindos da referência única do plugin
// (classes/references/tainacan-ids.php), que os injeta em
// window.TMSP_TAINACAN_IDS. Nenhum componente deve fixar esses IDs.
//
// Leitura preguiçosa (na hora da chamada, não no carregamento do bundle): o
// script inline e os bundles do Tainacan não têm ordem garantida entre si.

function ids() {
    return window.TMSP_TAINACAN_IDS || { collections: {}, metadata: {}, slugs: {} };
}

export function collectionId(key) {
    return Number(ids().collections[key]);
}

export function metadatumId(key) {
    return Number(ids().metadata[key]);
}

/*
 * Slug de item (post_name) em uma URL de ficha `/{slug da coleção}/{item}/`,
 * em minúsculas; '' se a URL não é de uma ficha dessa coleção. O slug da
 * coleção vem de TainacanIds::COLLECTION_SLUGS (chave de for_js()['slugs']).
 */
export function itemSlugFromUrl(collectionKey, url) {
    const collectionSlug = (ids().slugs || {})[collectionKey];

    if (!collectionSlug || !url)
        return '';

    const escapedSlug = String(collectionSlug).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const match = String(url).match(new RegExp('/' + escapedSlug + '/([^/?#]+)/?', 'i'));

    return match ? decodeURIComponent(match[1]).toLowerCase() : '';
}
