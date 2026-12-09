import { Controller } from '@hotwired/stimulus';

/**
 * Étape Structure : arbre épuré + panneau de réglages.
 *
 * Chaque niveau a une ligne dans l'arbre (`[data-tree-level]`) et un bloc de réglages dans le panneau
 * (`[data-level-panel]`), reliés par `data-index` (l'indice de la ligne dans la collection Symfony). L'ordre de la
 * chaîne est celui des lignes de l'arbre ; il est recopié dans le champ `position` de chaque bloc.
 * Le niveau élément (`data-element-level`, posé côté serveur depuis NodeType) reste en dernier.
 * Les résumés des lignes (« × 2 · 30 ECTS ») sont recalculés à chaque changement, avec les textes fournis par la page.
 */
export default class extends Controller {
    static targets = ['tree', 'panels', 'help', 'addMenu', 'addWrap', 'durationBound', 'durationLevel', 'durationNotice', 'ecTypeList', 'parcours'];
    static values = { labels: Object, numbering: Object, rowPrototype: String, panelPrototype: String, ecTypePrototype: String, index: Number, ecTypeIndex: Number };

    connect() {
        // durée déjà orpheline à l'affichage (niveau retiré de la chaîne enregistrée) : le signalement reste
        this.durationCleared = this.hasDurationNoticeTarget && !this.durationNoticeTarget.hidden;
        this.layout();
        // rafraîchissement par morphing après un enregistrement : le contrôleur reste connecté, mais ce qu'il écrit
        // (résumés, aperçu de numérotation…) est remis à l'état du serveur → on recalcule
        // La sélection et les « Plus de réglages » ouverts sont rétablis : le HTML du serveur les referme.
        this.openDetails = new Set();
        this.onToggle = (event) => {
            const panel = event.target.closest?.('[data-level-panel]');
            if (!panel || event.target.tagName !== 'DETAILS') return;
            if (event.target.open) this.openDetails.add(panel.dataset.index);
            else this.openDetails.delete(panel.dataset.index);
        };
        this.panelsTarget.addEventListener('toggle', this.onToggle, true);
        this.onMorph = () => {
            this.layout();
            this.openDetails.forEach((index) => {
                const details = this.panel(index)?.querySelector('details');
                if (details) details.open = true;
            });
            if (this.selected !== undefined && this.selected !== null && this.panel(this.selected)) this.show(this.selected, false);
        };
        document.addEventListener('turbo:morph', this.onMorph);
        // après un enregistrement refusé, ouvrir le premier niveau en erreur
        const invalid = this.element.querySelector('[data-level-panel][data-invalid]');
        if (invalid) this.show(invalid.dataset.index);
    }

    disconnect() {
        document.removeEventListener('turbo:morph', this.onMorph);
        this.panelsTarget.removeEventListener('toggle', this.onToggle, true);
    }

    // --- sélection -------------------------------------------------------------------------------------------

    select(event) {
        if (event.type === 'keydown') event.preventDefault();
        this.show(event.currentTarget.dataset.index);
    }

    show(index, reveal = true) {
        this.selected = index;
        this.panels().forEach((panel) => { panel.hidden = panel.dataset.index !== String(index); });
        // écran étroit : le panneau est sous l'arbre, on l'amène à l'écran
        const shown = this.panel(index);
        if (reveal && shown && !window.matchMedia('(min-width: 900px)').matches) shown.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        this.rows().forEach((row) => row.setAttribute('aria-selected', row.dataset.index === String(index) ? 'true' : 'false'));
        this.helpTarget.hidden = this.panels().some((panel) => !panel.hidden);
    }

    // --- édition de la chaîne -------------------------------------------------------------------------------

    toggleAddMenu() {
        const used = new Set(this.rows().map((row) => row.dataset.treeLevel));
        let offered = 0;
        this.addMenuTarget.querySelectorAll('[data-type-key]').forEach((button) => {
            button.hidden = used.has(button.dataset.typeKey);
            if (!button.hidden) offered += 1;
        });
        this.addMenuTarget.querySelector('[data-add-empty]').hidden = offered > 0;
        this.addMenuTarget.hidden = !this.addMenuTarget.hidden;
    }

    /**
     * Ajoute un niveau du type choisi, puis l'ouvre dans le panneau. Les niveaux de temps (année, semestre…) restent
     * au-dessus des autres : un niveau de temps s'ajoute après le dernier niveau de temps, un autre juste avant le
     * niveau élément (là où se trouve le bouton « + niveau »).
     */
    addLevel(event) {
        const { typeKey, typeLabel, temporal } = event.currentTarget.dataset;
        const index = String(this.indexValue);
        this.indexValue += 1;

        this.panelsTarget.insertAdjacentHTML('beforeend', this.panelPrototypeValue.replaceAll('__name__', index));
        const panel = this.panel(index);
        panel.querySelector('[data-field="typeKey"]').value = typeKey;
        panel.querySelectorAll('[data-level-label]').forEach((el) => { el.textContent = typeLabel; });

        const template = document.createElement('template');
        template.innerHTML = this.rowPrototypeValue.replaceAll('__name__', index).trim();
        const row = template.content.firstElementChild;
        row.dataset.treeLevel = typeKey;
        if (temporal === '1') row.dataset.temporal = '';
        row.querySelector('[data-level-label]').textContent = typeLabel;
        const before = temporal === '1' ? this.rows().find((r) => !r.hasAttribute('data-temporal')) : this.elementRow();
        this.treeTarget.insertBefore(row, before ?? this.addWrapTarget);

        this.addMenuTarget.hidden = true;
        this.layout();
        this.show(index);
    }

    up(event) {
        const row = this.rowOf(event);
        const previous = row?.previousElementSibling;
        if (previous && this.canSwap(previous, row)) this.treeTarget.insertBefore(row, previous);
        this.layout();
    }

    down(event) {
        const row = this.rowOf(event);
        const next = row?.nextElementSibling;
        if (next && this.canSwap(row, next)) this.treeTarget.insertBefore(next, row);
        this.layout();
    }

    /** `upper` et `lower` (voisins) peuvent s'échanger : niveaux de la chaîne, hors niveau élément, sans faire passer un niveau de temps sous un autre. */
    canSwap(upper, lower) {
        return upper.matches('[data-tree-level]') && lower.matches('[data-tree-level]')
            && !lower.matches('[data-element-level]')
            && upper.hasAttribute('data-temporal') === lower.hasAttribute('data-temporal');
    }

    remove(event) {
        const panel = event.currentTarget.closest('[data-level-panel]');
        this.row(panel.dataset.index)?.remove();
        panel.remove();
        this.show(null);
        this.layout();
    }

    addEcType() {
        const html = this.ecTypePrototypeValue.replaceAll('__name__', String(this.ecTypeIndexValue));
        this.ecTypeIndexValue += 1;
        this.ecTypeListTarget.insertAdjacentHTML('beforeend', html);
        this.ecTypeListTarget.lastElementChild?.querySelector('input[type="text"]')?.focus();
        this.layout();
    }

    removeEcType(event) {
        event.currentTarget.closest('[data-ec-type]')?.remove();
        this.layout();
    }

    /** Un réglage a changé : contraintes entre réglages, puis l'arbre. */
    changed(event) {
        const field = event.target;
        if (field.matches?.('[data-field="locked"]') && field.value === '1') {
            const count = field.closest('[data-level-panel]').querySelector('[data-count-field]');
            // premier niveau : pas de nombre saisi (il découle de la durée), le verrou ne le touche pas
            if (count.hidden) { this.layout(); return; }
            const mode = count.querySelector('[data-bound-target="mode"]');
            const value = count.querySelector('input[data-bound-target="value"]');
            if (mode.value !== 'exact') {
                // verrouillé ⇒ nombre exact ; valeur proposée : le minimum actuel
                if (value.value === '') value.value = '1';
                mode.value = 'exact';
                mode.dispatchEvent(new Event('change', { bubbles: true }));
            }
        }
        if (field.matches?.('[data-ec-type] input[type="text"]')) field.size = Math.max(6, field.value.length);
        this.layout();
    }

    // --- mise en page ---------------------------------------------------------------------------------------

    layout() {
        const rows = this.rows();
        const last = rows.length - 1;
        const elementAtEnd = rows[last]?.matches('[data-element-level]');
        const aboveIndex = elementAtEnd && last >= 2 ? last - 1 : -1;
        const coefficient = aboveIndex >= 0 && this.field(rows[aboveIndex], 'ecLink')?.value === 'coefficient';

        rows.forEach((row, i) => {
            const panel = this.panel(row.dataset.index);
            if (!panel) return;
            this.field(row, 'position').value = String(i);
            const isElement = row.matches('[data-element-level]');
            const coefRow = isElement && coefficient;
            row.style.marginLeft = `${(coefRow ? i - 1 : i) * 22}px`;

            // nombre : déduit de la durée pour le premier niveau, sinon « Nombre par <parent> »
            panel.querySelector('[data-count-field]').hidden = i === 0;
            panel.querySelector('[data-count-derived]').hidden = i !== 0;
            const parent = i === 0 ? null : rows[coefRow ? i - 2 : i - 1];
            panel.querySelector('[data-count-label]').textContent = this.labelsValue.countPer.replace('%parent%', parent ? this.lower(this.labelOf(parent)) : '');

            // verrouillé ⇒ seul « exactement » reste proposé
            const locked = this.field(row, 'locked')?.value === '1';
            panel.querySelectorAll('[data-count-field] [data-bound-target="mode"] option').forEach((option) => { option.disabled = locked && i > 0 && option.value !== 'exact'; });
            row.querySelector('[data-icon="locked"]').hidden = !locked;
            row.querySelector('[data-icon="editable"]').hidden = locked;

            // « Les EC… » : seulement le niveau juste au-dessus du niveau élément (et pas le premier)
            const linkField = panel.querySelector('[data-ec-link-field]');
            linkField.hidden = i !== aboveIndex;
            const link = this.field(row, 'ecLink');
            if (i !== aboveIndex && link && link.value !== 'contains') link.value = 'contains';
            panel.querySelector('[data-ec-link-note]').hidden = link?.value !== 'coefficient';

            // ECTS : saisis une seule fois par branche. Sous un niveau qui les saisit (ou pour des EC rattachés par
            // coefficient, dont les ECTS se saisissent au niveau au-dessus), le réglage disparaît et reste « libres ».
            const ectsMode = this.field(row, 'ectsMode');
            if (ectsMode) {
                const owner = coefRow ? rows[aboveIndex] : rows.slice(0, i).find((above) => this.field(above, 'ectsMode')?.value === 'node');
                if (owner && ectsMode.value !== 'free') ectsMode.value = 'free';
                panel.querySelector('[data-ects-field]').hidden = Boolean(owner);
                const note = panel.querySelector('[data-ects-elsewhere]');
                note.hidden = !owner;
                note.textContent = owner ? this.labelsValue.ectsElsewhere.replace('%level%', this.lower(this.labelOf(owner))) : '';
                panel.querySelector('[data-ects-bound]').hidden = ectsMode.value === 'free';
            }

            // « Parcours autorisés » suit le premier niveau
            if (i === 0 && this.hasParcoursTarget) {
                const slot = panel.querySelector('[data-parcours-slot]');
                if (slot && !slot.contains(this.parcoursTarget)) slot.appendChild(this.parcoursTarget);
            }

            const coef = row.querySelector('[data-coef]');
            coef.hidden = !coefRow;
            coef.textContent = coefRow ? this.labelsValue.coef.replace('%level%', this.labelOf(rows[aboveIndex])) : '';

            // monter / descendre : seulement quand l'échange est permis
            const upButton = panel.querySelector('[data-action="structure-tree#up"]');
            if (upButton) upButton.disabled = i === 0 || !this.canSwap(rows[i - 1], row);
            const downButton = panel.querySelector('[data-action="structure-tree#down"]');
            if (downButton) downButton.disabled = i === last || !this.canSwap(row, rows[i + 1]);
        });

        // « + niveau » se place là où s'insère un nouveau niveau : juste au-dessus du niveau élément, à sa hauteur
        const element = this.elementRow();
        this.treeTarget.insertBefore(this.addWrapTarget, element);
        this.addWrapTarget.style.marginLeft = element ? element.style.marginLeft : `${Math.max(0, last + 1) * 22}px`;
        this.syncDurationLevels(rows);
        this.summarize(rows);
        this.previewNumbers(rows);
    }

    // --- numérotation -----------------------------------------------------------------------------------------

    /**
     * Aperçu des numéros de chaque niveau (« Semestre 1, Semestre 2… », « UE 1.1, UE 1.2… ») avec le format choisi
     * pour ce diplôme ou, à défaut, celui du type. Même règle que App\Maquette\Numbering : préfixe du plus proche
     * niveau numéroté au-dessus, sauf comptage continu (sans préfixe) ; un niveau non numéroté est transparent.
     */
    previewNumbers(rows) {
        const meta = (row) => this.numberingValue[row.dataset.treeLevel] ?? { numbered: false };
        const style = (row) => this.field(row, 'numberStyle')?.value || meta(row).style || 'decimal';
        const start = (row) => Math.max(1, parseInt(this.field(row, 'startAt')?.value, 10) || 1);
        rows.forEach((row, i) => {
            const panel = this.panel(row.dataset.index);
            const out = panel?.querySelector('[data-number-preview]');
            const select = this.field(row, 'numberStyle');
            if (!out || !select) return;
            const m = meta(row);
            // option vide : dire quel format du type elle garde
            const empty = select.querySelector('option[value=""]');
            if (empty) empty.textContent = this.labelsValue.numberDefault.replace('%style%', this.labelsValue.numberStyles[m.style] ?? m.style ?? '');
            select.disabled = !m.numbered;
            if (!m.numbered) {
                out.textContent = this.labelsValue.numberNone;
                return;
            }
            // préfixe : premier nœud de chaque niveau numéroté au-dessus
            let prefix = '';
            rows.slice(0, i).forEach((above) => {
                const am = meta(above);
                if (!am.numbered) return;
                const idx = this.formatNumber(start(above), style(above));
                prefix = am.global || prefix === '' ? idx : `${prefix}.${idx}`;
            });
            const refs = [0, 1, 2].map((k) => {
                const idx = this.formatNumber(start(row) + k, style(row));
                return `${m.label} ${m.global || prefix === '' ? idx : `${prefix}.${idx}`}`;
            });
            out.textContent = this.labelsValue.numberPreview.replace('%refs%', `${refs.join(', ')}…`);
        });
    }

    formatNumber(n, style) {
        if (style === 'alpha' || style === 'alpha_upper') {
            let s = '';
            for (let k = n; k > 0; k = Math.floor((k - 1) / 26)) s = String.fromCharCode(97 + ((k - 1) % 26)) + s;
            return style === 'alpha_upper' ? s.toUpperCase() : s;
        }
        if (style === 'roman') {
            const map = [[1000, 'm'], [900, 'cm'], [500, 'd'], [400, 'cd'], [100, 'c'], [90, 'xc'], [50, 'l'], [40, 'xl'], [10, 'x'], [9, 'ix'], [5, 'v'], [4, 'iv'], [1, 'i']];
            let out = '';
            let k = n;
            map.forEach(([v, sym]) => { while (k >= v) { out += sym; k -= v; } });
            return out;
        }
        return String(n);
    }

    /**
     * La liste du niveau de durée ne propose que les niveaux temporels de la chaîne, dans l'ordre. Si le niveau choisi
     * quitte la chaîne, la durée est effacée (pas reportée sur un autre niveau) et la ligne de durée le signale.
     */
    syncDurationLevels(rows) {
        const select = this.durationLevelTarget;
        const current = select.value;
        const temporal = rows.filter((row) => row.hasAttribute('data-temporal'));
        const wanted = temporal.map((row) => row.dataset.treeLevel);
        if (current !== '' && !wanted.includes(current)) {
            this.clearDuration();
            this.durationCleared = true;
        }
        const empty = current === '' || !wanted.includes(current);
        if (!empty) this.durationCleared = false;
        const values = (empty ? [''] : []).concat(wanted);
        if (values.join('|') !== [...select.options].map((option) => option.value).join('|')) {
            select.replaceChildren(
                ...(empty ? [new Option('—', '')] : []),
                ...temporal.map((row) => new Option(this.lower(this.labelOf(row)), row.dataset.treeLevel)),
            );
            select.value = empty ? '' : current;
        }
        if (this.hasDurationNoticeTarget) this.durationNoticeTarget.hidden = !(empty && this.durationCleared);
    }

    clearDuration() {
        const mode = this.durationBoundTarget.querySelector('[data-bound-target="mode"]');
        this.durationBoundTarget.querySelectorAll('input').forEach((input) => { input.value = ''; });
        mode.value = 'none';
        // sans propagation : seule la borne (bound#update) doit réagir, pas une nouvelle mise en page
        mode.dispatchEvent(new Event('change'));
    }

    summarize(rows) {
        const duration = this.boundOf(this.durationBoundTarget);
        const durationKey = this.durationLevelTarget.value || rows[0]?.dataset.treeLevel;
        rows.forEach((row, i) => {
            const panel = this.panel(row.dataset.index);
            if (!panel) return;
            const parts = [];
            const count = i === 0 ? this.firstCount(rows, duration, durationKey) : this.boundText('count', this.boundOf(panel.querySelector('[data-count-field]')));
            if (count) parts.push(count);
            if (this.field(row, 'ectsMode')?.value !== 'free') {
                const ects = this.boundText('ects', this.boundOf(panel.querySelector('[data-ects-bound]')));
                if (ects) parts.push(ects);
            }
            const types = panel.querySelectorAll('[data-ec-type]').length;
            if (panel.querySelector('[data-ec-types]')) parts.push((types === 1 ? this.labelsValue.typesOne : this.labelsValue.typesMany).replace('%n%', types));
            row.querySelector('[data-summary]').textContent = parts.join(' · ');
            row.querySelector('[data-icon="duration"]').hidden = !(duration.mode !== 'none' && row.dataset.treeLevel === durationKey);
        });
    }

    /** Nombre du premier niveau : comme DurationMath::firstLevelBound() (minimum arrondi au-dessus, maximum au-dessous). */
    firstCount(rows, duration, durationKey) {
        const at = rows.findIndex((row) => row.dataset.treeLevel === durationKey);
        if (at < 0) return '';
        const { min, max } = this.minMax(duration);
        if (min === null && max === null) return '';
        let factor = 1;
        for (let i = 1; i <= at; i += 1) {
            const count = this.minMax(this.boundOf(this.panel(rows[i].dataset.index).querySelector('[data-count-field]')));
            factor *= count.min > 0 ? count.min : 1;
        }
        return this.boundText('count', this.fromMinMax(min === null ? null : Math.ceil(min / factor), max === null ? null : Math.floor(max / factor)));
    }

    /** Borne du formulaire (mode + nombres) → minimum / maximum, comme BoundType. */
    minMax({ mode, value, upper }) {
        if (value === null) return { min: null, max: null };
        switch (mode) {
            case 'exact': return { min: value, max: value };
            case 'between': return { min: value, max: upper };
            case 'min': return { min: value, max: null };
            case 'max': return { min: null, max: value };
            default: return { min: null, max: null };
        }
    }

    /** Minimum / maximum → borne du formulaire, comme BoundType::viewData(). */
    fromMinMax(min, max) {
        if (min === null && max === null) return { mode: 'none', value: null, upper: null };
        if (min === max) return { mode: 'exact', value: min, upper: null };
        if (min !== null && max !== null) return { mode: 'between', value: min, upper: max };
        return min !== null ? { mode: 'min', value: min, upper: null } : { mode: 'max', value: max, upper: null };
    }

    boundText(kind, { mode, value, upper }) {
        const l = this.labelsValue[kind];
        if (value === null || !l[mode]) return '';
        if (mode === 'between' && upper === null) return '';
        return l[mode].replace('%n%', value).replace('%min%', value).replace('%max%', upper);
    }

    boundOf(container) {
        const number = (el) => (el && el.value !== '' ? Number(el.value) : null);
        return {
            mode: container?.querySelector('[data-bound-target="mode"]')?.value ?? 'none',
            value: number(container?.querySelector('input[data-bound-target="value"]')),
            upper: number(container?.querySelector('input[data-bound-target="upper"]')),
        };
    }

    // --- accès ----------------------------------------------------------------------------------------------

    rows() {
        return [...this.treeTarget.querySelectorAll(':scope > [data-tree-level]')];
    }

    panels() {
        return [...this.panelsTarget.querySelectorAll(':scope > [data-level-panel]')];
    }

    row(index) {
        return this.treeTarget.querySelector(`:scope > [data-tree-level][data-index="${index}"]`);
    }

    panel(index) {
        return this.panelsTarget.querySelector(`:scope > [data-level-panel][data-index="${index}"]`);
    }

    elementRow() {
        return this.treeTarget.querySelector(':scope > [data-tree-level][data-element-level]');
    }

    rowOf(event) {
        return this.row(event.currentTarget.closest('[data-level-panel]').dataset.index);
    }

    /** Champ `data-field` du bloc de réglages d'une ligne de l'arbre. */
    field(row, name) {
        return this.panel(row.dataset.index)?.querySelector(`[data-field="${name}"]`);
    }

    labelOf(row) {
        return row.querySelector('[data-level-label]').textContent.trim();
    }

    /** Libellé dans une phrase : « Semestre » → « semestre », mais « UE » reste « UE » (cf. _structure_tree.html.twig). */
    lower(label) {
        return label.length > 1 && label[1] === label[1].toLowerCase() ? label[0].toLowerCase() + label.slice(1) : label;
    }
}
