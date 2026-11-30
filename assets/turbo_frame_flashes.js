/**
 * Messages flash après une action dans un <turbo-frame> : Turbo ne garde que le contenu
 * du cadre, les toasts (rendus hors du cadre, cf. base.html.twig) seraient perdus.
 * On les reprend dans la réponse et on les affiche comme lors d'une navigation complète.
 */
document.addEventListener('turbo:frame-render', async (event) => {
    const html = await event.detail.fetchResponse?.responseHTML;
    if (!html) return;
    const toasts = new DOMParser().parseFromString(html, 'text/html').getElementById('flash_toasts');
    if (!toasts) return;
    document.getElementById('flash_toasts')?.remove();
    document.body.prepend(document.importNode(toasts, true));
});
