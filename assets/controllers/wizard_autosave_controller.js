import { Controller } from '@hotwired/stimulus';

/**
 * Étapes d'une version de diplôme : le formulaire de l'étape (`#wizard-form`) s'enregistre tout seul.
 *
 * On compare l'état du formulaire à celui du dernier enregistrement après chaque changement : valeur
 * modifiée (`change`), bouton (ajouter, retirer, monter… : vérifié juste après son action) ou ligne
 * ajoutée / retirée par un script (observée). S'il diffère, le formulaire est envoyé par Turbo : le
 * serveur enregistre et recharge l'étape (défilement conservé), ou la réaffiche avec ses erreurs si
 * la saisie n'est pas valide. La confirmation d'impact (contrôleur `impact`) s'applique à l'envoi.
 */
export default class extends Controller {
    static values = { form: { type: String, default: 'wizard-form' } };

    connect() {
        this.rebaseline();
        this.element.addEventListener('change', this.onChange);
        this.element.addEventListener('click', this.onClick);
        document.addEventListener('turbo:morph', this.rebaseline);
        // l'état n'est retenu qu'une fois l'envoi parti (pas s'il est arrêté par la confirmation d'impact)
        document.addEventListener('turbo:submit-start', this.onSubmitStart);
        this.observer = new MutationObserver(() => this.schedule(300));
        const form = this.form;
        if (form) this.observer.observe(form, { childList: true, subtree: true });
    }

    disconnect() {
        this.element.removeEventListener('change', this.onChange);
        this.element.removeEventListener('click', this.onClick);
        document.removeEventListener('turbo:morph', this.rebaseline);
        document.removeEventListener('turbo:submit-start', this.onSubmitStart);
        this.observer?.disconnect();
        clearTimeout(this.timer);
        clearTimeout(this.initTimer);
    }

    get form() {
        return document.getElementById(this.formValue);
    }

    /** État de référence : celui qui vient d'être enregistré (ou affiché). */
    baseline = () => {
        clearTimeout(this.timer);
        this.saved = this._state();
    };

    /**
     * Référence prise tout de suite, puis reprise une fois les contrôleurs de la page connectés :
     * certains ajustent le formulaire à l'affichage (paramètres de règle masqués désactivés, blocs
     * remis dans l'ordre de l'arbre). Sans cela, la page paraîtrait modifiée sans qu'on touche à rien
     * et l'enregistrement partirait (puis buterait sur la case d'accord, en boucle).
     */
    rebaseline = () => {
        this.baseline();
        clearTimeout(this.initTimer);
        this.initTimer = setTimeout(this.baseline, 0);
    };

    onSubmitStart = (event) => {
        if (event.target === this.form) this.saved = this._state();
    };

    _owns(el) {
        const form = this.form;

        return null !== form && el instanceof Element && (el.form === form || form.contains(el));
    }

    onChange = (event) => {
        if (this._owns(event.target)) this.schedule(0);
    };

    onClick = (event) => {
        const button = event.target instanceof Element ? event.target.closest('button') : null;
        if (button && this._owns(button) && 'submit' !== button.type) this.schedule(50);
    };

    schedule(delay) {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.save(), delay);
    }

    save() {
        const form = this.form;
        if (!form || this._state() === this.saved) return;
        // champ en cours de saisie : on attend qu'il soit quitté (événement `change`)
        if (document.activeElement && form.contains(document.activeElement) && document.activeElement.matches('input:not([type=checkbox]):not([type=radio]), textarea')
            && document.activeElement.value !== document.activeElement.defaultValue) return;
        form.requestSubmit();
    }

    _state() {
        const form = this.form;
        if (!form) return '';

        // ni l'accord d'impact, ni le jeton CSRF : csrf_protection_controller remplace sa valeur à la
        // première tentative d'envoi (même bloquée par la case d'accord), ce qui ferait croire à une
        // modification et relancerait l'enregistrement en boucle.
        const entries = [...new FormData(form)].filter(([k, v]) => typeof v === 'string' && k !== 'confirmImpact' && !/(^|\[)_token\]?$/.test(k));
        // trié par nom (tri stable : l'ordre des valeurs d'un même champ compte) : un script qui
        // déplace des blocs dans la page (arbre de la structure) ne change pas ce qui est enregistré
        entries.sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0));

        return new URLSearchParams(entries).toString();
    }
}
