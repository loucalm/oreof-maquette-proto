import { Controller } from '@hotwired/stimulus';

/**
 * Choix du formulaire d'une entrée du canevas en deux listes : le formulaire de départ, puis
 * sa variante (« Défaut » = le formulaire de départ). Les deux listes n'ont pas de nom : elles
 * renseignent le vrai champ `form` (liste masquée), seul envoyé.
 */
export default class extends Controller {
    static targets = ['root', 'variant', 'field'];
    static values = { tree: Array, defaultLabel: String, noneLabel: String };

    pickRoot() {
        const root = this.treeValue.find((r) => r.key === this.rootTarget.value);
        this.variantTarget.replaceChildren();
        if (!root) {
            this.variantTarget.append(new Option(this.noneLabelValue, ''));
            this.variantTarget.disabled = true;
            return this._set('');
        }
        this.variantTarget.disabled = false;
        this.variantTarget.append(new Option(this.defaultLabelValue, root.key));
        root.variants.forEach((v) => this.variantTarget.append(new Option(v.label, v.key)));
        this._set(root.key);
    }

    pickVariant() {
        this._set(this.variantTarget.value);
    }

    _set(key) {
        this.fieldTarget.value = key;
        this.fieldTarget.dispatchEvent(new Event('change', { bubbles: true }));
    }
}
