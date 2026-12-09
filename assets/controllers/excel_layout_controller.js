import { Controller } from '@hotwired/stimulus';

/*
 * MAQUETTE — éditeur de disposition des exports Excel d'un type de diplôme.
 *
 * Le SES part d’un modèle (tiré des annexes MCCC actuelles), puis coche et ordonne les colonnes du tableau
 * et les champs d’en-tête ; le placement des cellules est automatique (buildSheet). Rien n’est propre à un
 * diplôme : colonnes et champs piochent dans un catalogue de données génériques. La disposition est gardée
 * dans le navigateur (localStorage) ; « Télécharger un exemple » envoie les cellules calculées au serveur.
 */

const HEAD_FILL = 'F4B083';
const TOTAL_FILL = 'AFAFAF';

// ---------- catalogue des données ----------
const SOURCES = [
    ['Structure', [
        ['semestre.code', 'Semestre'], ['ue.code', 'UE — code'], ['ue.libelle', 'UE — intitulé'],
        ['ec.code', 'EC — code'], ['ec.apogee', 'EC — code Apogée'], ['ec.libelle', 'EC — intitulé'],
        ['ec.libelle_en', 'EC — intitulé en anglais'], ['ec.responsable', 'EC — responsable'],
        ['ec.langue', 'EC — langue d’enseignement'], ['ec.langue_support', 'EC — langue du support'],
        ['ec.support_en', 'EC — support en anglais (O/N)'], ['ec.mutualise', 'EC — mutualisé (O/N)'],
        ['ec.type', 'EC — type d’enseignement'], ['ec.competences', 'EC — compétences mobilisées'], ['ec.ects', 'ECTS', true],
    ]],
    ['Volumes horaires', [
        ['h.cm', 'Présentiel — CM', true], ['h.td', 'Présentiel — TD', true], ['h.tp', 'Présentiel — TP', true],
        ['h.presentiel', 'Total présentiel', true], ['hd.cm', 'Distanciel — CM', true], ['hd.td', 'Distanciel — TD', true],
        ['hd.tp', 'Distanciel — TP', true], ['hd.total', 'Total distanciel', true], ['h.total', 'Total horaire', true],
        ['h.travail', 'Travail étudiant', true], ['h.projet', 'Heures projet', true], ['h.vol_etudiant', 'Volume étudiant', true],
        ['g.cm', 'Nombre de groupes — CM', true], ['g.td', 'Nombre de groupes — TD', true], ['g.tp', 'Nombre de groupes — TP', true],
    ]],
    ['MCCC', [
        ['mccc.cci', '1ʳᵉ session — CCi (X)'], ['mccc.cc', '1ʳᵉ session — CC (X)'], ['mccc.ct', '1ʳᵉ session — CT (X)'],
        ['mccc.sc_lt10_sans_tp', '2ⁿᵈᵉ chance — CC < 10, sans TP'], ['mccc.sc_lt10_avec_tp', '2ⁿᵈᵉ chance — CC < 10, avec TP'],
        ['mccc.sc_ge10', '2ⁿᵈᵉ chance — CC ≥ 10'], ['mccc.sc_100ct', '2ⁿᵈᵉ chance — cas 100 % CT'],
        ['mccc.pct', 'Épreuve — % (type = groupe au-dessus)', true], ['mccc.nb', 'Épreuve — nombre (type = groupe au-dessus)', true],
    ]],
    ['Compétences', [
        ['bcc.coeffs', 'Coefficients : une colonne par BCC', true], ['bcc.code', 'Bloc — code'], ['bcc.libelle', 'Bloc — intitulé'],
        ['comp.code', 'Compétence — code'], ['comp.libelle', 'Compétence — intitulé'], ['ref.libelle', 'Intitulé (bloc ou compétence)'],
    ]],
    ['Autre', [['', 'Vide (à remplir à la main)']]],
];
const NUMERIC = new Set(SOURCES.flatMap(([, items]) => items.filter((i) => i[2]).map((i) => i[0])));

const FIELDS = [
    ['accreditation', 'Période d’accréditation'], ['annee_univ', 'Année universitaire'], ['formation.type', 'Type de formation'],
    ['formation.domaine', 'Domaine'], ['formation.mention', 'Mention / spécialité'], ['formation.parcours', 'Parcours'],
    ['formation.annee_etude', 'Année d’études'], ['formation.semestre', 'Semestre'], ['formation.composante', 'Composante'],
    ['formation.site', 'Site de formation'], ['regime.fi', 'Régime — formation initiale (X)'], ['regime.fc', 'Régime — formation continue (X)'],
    ['regime.app', 'Régime — apprentissage (X)'], ['regime.cp', 'Régime — contrat de professionnalisation (X)'],
    ['resp.mention', 'Responsable de mention'], ['resp.parcours', 'Responsable de parcours'],
    ['total.heures', 'Total heures maquette'], ['total.travail', 'Total travail étudiant'], ['total.etudiant', 'Total heures étudiant'],
    ['date.conseil', 'Date du conseil de composante'], ['date.cfvu', 'Date de la CFVU'],
];

// ---------- données d'exemple ----------
const ec = (code, libelle, o) => ({ code, libelle, en: '', resp: 'Nom Prénom', langue: 'Français', support: 'N', mutu: 'N', type: 'Disciplinaire', comp: 'BC1', ects: 3, cm: 0, td: 0, tp: 0, dcm: 0, dtd: 0, dtp: 0, te: 0, projet: 0, gcm: 1, gtd: 2, gtp: 0, mccc: 'cc', tpEval: false, bcc: [1, 0, 0], ...o });
const SAMPLE = [
    { code: 'S1', ues: [
        { code: 'UE 1', libelle: 'Fondamentaux de la discipline', ecs: [
            ec('EC 1.1', 'Introduction à la discipline', { apogee: 'XA10C011', en: 'Introduction to the field', ects: 4, cm: 12, td: 18, te: 20, comp: 'BC1', bcc: [2, 1, 0] }),
            ec('EC 1.2', 'Méthodes et outils', { apogee: 'XA10C012', en: 'Methods and tools', ects: 3, td: 12, tp: 12, gtp: 3, tpEval: true, mccc: 'cc', bcc: [1, 0, 1] }),
        ] },
        { code: 'UE 2', libelle: 'Méthodologie du travail universitaire', ecs: [
            ec('EC 2.1', 'Expression écrite et orale', { apogee: 'XA10C021', en: 'Written and oral communication', ects: 2, td: 18, mccc: 'cci', comp: 'BC2', bcc: [0, 1, 0] }),
        ] },
    ] },
    { code: 'S2', ues: [
        { code: 'UE 3', libelle: 'Ouverture professionnelle', ecs: [
            ec('EC 3.1', 'Projet personnel et professionnel', { apogee: 'XA20C031', en: 'Career project', ects: 3, cm: 6, td: 12, dtd: 6, te: 30, projet: 15, mccc: 'ct', comp: 'BC3', bcc: [0, 0, 2] }),
        ] },
    ] },
];
const BCC = [
    { code: 'BC 1', libelle: 'Analyser une situation propre au domaine', comps: [['1A', 'Identifier les sources pertinentes'], ['1B', 'Mobiliser les concepts fondamentaux']] },
    { code: 'BC 2', libelle: 'Communiquer et transmettre', comps: [['2A', 'Rédiger un écrit argumenté'], ['2B', 'Présenter oralement un travail']] },
    { code: 'BC 3', libelle: 'Construire son projet professionnel', comps: [['3A', 'Se situer dans un environnement professionnel']] },
];
const allEcs = SAMPLE.flatMap((s) => s.ues.flatMap((u) => u.ecs));
const pres = (e) => e.cm + e.td + e.tp;
const dist = (e) => e.dcm + e.dtd + e.dtp;
const SAMPLE_FIELDS = {
    accreditation: '2024-2028', annee_univ: '2026-2027', 'formation.type': 'Licence', 'formation.domaine': 'Arts, lettres, langues',
    'formation.mention': 'Langues, littératures et civilisations étrangères', 'formation.parcours': 'Anglais', 'formation.annee_etude': '1ère année',
    'formation.semestre': 'S1', 'formation.composante': 'UFR Lettres et sciences humaines', 'formation.site': 'Troyes',
    'regime.fi': 'X', 'regime.fc': 'X', 'regime.app': '', 'regime.cp': '', 'resp.mention': 'Nom Prénom', 'resp.parcours': 'Nom Prénom',
    'total.heures': allEcs.reduce((t, e) => t + pres(e) + dist(e), 0), 'total.travail': allEcs.reduce((t, e) => t + e.te, 0),
    'total.etudiant': allEcs.reduce((t, e) => t + pres(e) + dist(e) + e.te, 0), 'date.conseil': '', 'date.cfvu': '',
};

const hash = (s) => [...s].reduce((h, ch) => (h * 31 + ch.charCodeAt(0)) >>> 0, 7);
const blank = (n) => (n ? n : '');

function resolve(source, ctx, leaf) {
    if (ctx.bloc) {
        const { bloc, comp } = ctx;
        switch (source) {
            case 'bcc.code': return comp ? '' : bloc.code;
            case 'bcc.libelle': return comp ? '' : bloc.libelle;
            case 'comp.code': return comp ? comp[0] : '';
            case 'comp.libelle': return comp ? comp[1] : '';
            case 'ref.libelle': return comp ? comp[1] : bloc.libelle;
            default: return '';
        }
    }
    const { sem, ue, ec: e, firstOfSem, firstOfUe } = ctx;
    const cc = e.mccc === 'cc'; const ct = e.mccc === 'ct';
    const h = hash(`${leaf.parentLabel}|${e.code}`);
    switch (source) {
        case 'semestre.code': return firstOfSem ? sem.code : '';
        case 'ue.code': return firstOfUe ? ue.code : '';
        case 'ue.libelle': return firstOfUe ? ue.libelle : '';
        case 'ec.code': return e.code;
        case 'ec.apogee': return e.apogee ?? '';
        case 'ec.libelle': return e.libelle;
        case 'ec.libelle_en': return e.en;
        case 'ec.responsable': return e.resp;
        case 'ec.langue': case 'ec.langue_support': return e.langue;
        case 'ec.support_en': return e.support;
        case 'ec.mutualise': return e.mutu;
        case 'ec.type': return e.type;
        case 'ec.competences': return e.comp;
        case 'ec.ects': return e.ects;
        case 'h.cm': return blank(e.cm);
        case 'h.td': return blank(e.td);
        case 'h.tp': return blank(e.tp);
        case 'h.presentiel': return blank(pres(e));
        case 'hd.cm': return blank(e.dcm);
        case 'hd.td': return blank(e.dtd);
        case 'hd.tp': return blank(e.dtp);
        case 'hd.total': return blank(dist(e));
        case 'h.total': return blank(pres(e) + dist(e));
        case 'h.travail': return blank(e.te);
        case 'h.projet': return blank(e.projet);
        case 'h.vol_etudiant': return blank(pres(e) + dist(e) + e.te);
        case 'g.cm': return blank(e.cm ? e.gcm : 0);
        case 'g.td': return blank(e.td ? e.gtd : 0);
        case 'g.tp': return blank(e.tp ? e.gtp : 0);
        case 'mccc.cci': return e.mccc === 'cci' ? 'X' : '';
        case 'mccc.cc': return cc ? 'X' : '';
        case 'mccc.ct': return ct ? 'X' : '';
        case 'mccc.sc_lt10_sans_tp': return cc && !e.tpEval ? 'CT' : '';
        case 'mccc.sc_lt10_avec_tp': return cc && e.tpEval ? 'CT + TP' : '';
        case 'mccc.sc_ge10': return cc ? 'Note CC' : '';
        case 'mccc.sc_100ct': return ct ? 'CT' : '';
        case 'mccc.pct': return h % 3 ? [30, 40, 50, 60][h % 4] : '';
        case 'mccc.nb': return h % 3 ? 1 + (h % 2) : '';
        case 'bcc.coeffs': return blank(e.bcc[leaf.param] ?? 0);
        default: return '';
    }
}

function rowsFor(table) {
    if (table.kind === 'bcc') return BCC.flatMap((bloc) => [{ bloc }, ...bloc.comps.map((comp) => ({ bloc, comp }))]);
    const rows = [];
    for (const sem of SAMPLE) {
        let firstOfSem = true;
        for (const ue of sem.ues) {
            let firstOfUe = true;
            for (const e of ue.ecs) {
                rows.push({ sem, ue, ec: e, firstOfSem: firstOfSem || table.repeat, firstOfUe: firstOfUe || table.repeat });
                firstOfSem = false; firstOfUe = false;
            }
        }
    }
    return rows;
}

// ---------- adresses ----------
const letter = (n) => { let s = ''; for (; n > 0; n = Math.floor((n - 1) / 26)) s = String.fromCharCode(65 + ((n - 1) % 26)) + s; return s; };
const colIndex = (l) => [...l.toUpperCase()].reduce((n, ch) => n * 26 + ch.charCodeAt(0) - 64, 0);
function parseCell(ref, base = 0) {
    const m = /^\s*([A-Za-z]{1,3})\s*(\+?)\s*(\d{1,4})\s*$/.exec(ref ?? '');
    if (!m) return null;
    return { c: colIndex(m[1]), r: m[2] ? base + Number(m[3]) : Number(m[3]) };
}
const interp = (text) => (text ?? '').replace(/\{([\w.]+)\}/g, (all, k) => (k in SAMPLE_FIELDS ? String(SAMPLE_FIELDS[k]) : all));

// ---------- calcul d'un onglet : carte des cellules ----------
const depth = (n) => (n.children?.length ? 1 + Math.max(...n.children.map(depth)) : n.source === 'bcc.coeffs' ? 2 : 1);
const width = (n) => (n.children?.length ? n.children.reduce((t, c) => t + width(c), 0) : n.source === 'bcc.coeffs' ? BCC.length : 1);

export function buildSheet(sheet) {
    const cells = new Map(); const covered = new Set(); const merges = []; const widths = {}; const letters = {};
    let maxRow = 1; let maxCol = 1;
    const put = (r, c, cell, rs = 1, cs = 1) => {
        if (r < 1 || c < 1) return;
        rs = Math.max(1, rs); cs = Math.max(1, cs);
        cells.set(`${r}:${c}`, { ...cell, rs, cs });
        for (let i = 0; i < rs; i++) for (let j = 0; j < cs; j++) if (i || j) covered.add(`${r + i}:${c + j}`);
        if (rs > 1 || cs > 1) merges.push(`${letter(c)}${r}:${letter(c + cs - 1)}${r + rs - 1}`);
        maxRow = Math.max(maxRow, r + rs - 1); maxCol = Math.max(maxCol, c + cs - 1);
    };
    const placeItem = (it, pos, path) => {
        if (!pos) return;
        const span = Math.max(1, Number(it.span) || 1);
        if (it.kind === 'champ') {
            put(pos.r, pos.c, { v: it.label, b: true, path }, 1, span);
            const vs = Number(it.valueSpan) || 0;
            const vc = it.side === 'left' ? pos.c - vs : pos.c + span;
            if (vs > 0) put(pos.r, vc, { v: SAMPLE_FIELDS[it.source] ?? '', b: true, path }, 1, vs);
        } else {
            put(pos.r, pos.c, { v: interp(it.text), b: !!it.bold, size: it.big ? 13 : undefined, path }, 1, span);
        }
    };

    sheet.items.forEach((it, i) => placeItem(it, parseCell(it.cell), `items.${i}`));

    // tableau
    const t = sheet.table;
    const start = parseCell(t.cell) ?? { c: 1, r: 1 };
    const D = t.columns.length ? Math.max(...t.columns.map(depth)) : 0;
    const head = t.head && D > 0;
    const fill = (t.color || HEAD_FILL).replace('#', '');
    const leaves = [];
    const hcell = (level, col, rs, cs, v, path) => {
        if (head) put(start.r + level, col, { v, b: true, fill, align: 'center', wrap: true, border: true, path }, rs, cs);
    };
    const layout = (nodes, level, col, base, parentLabel) => {
        nodes.forEach((n, i) => {
            const path = `${base}.${i}`;
            const w = width(n);
            letters[path] = w > 1 ? `${letter(col)}–${letter(col + w - 1)}` : letter(col);
            if (n.children?.length) {
                const rs = D - level - depth(n) + 1;
                hcell(level, col, rs, w, n.label, path);
                layout(n.children, level + rs, col, `${path}.children`, n.label);
            } else if (n.source === 'bcc.coeffs') {
                const rs = D - level - 1;
                hcell(level, col, rs, w, n.label, path);
                BCC.forEach((b, k) => {
                    hcell(level + rs, col + k, 1, 1, b.code.replace(' ', ''), path);
                    leaves.push({ node: n, col: col + k, param: k, parentLabel });
                    if (n.width) widths[col + k] = Number(n.width);
                });
            } else {
                hcell(level, col, D - level, 1, n.label, path);
                leaves.push({ node: n, col, parentLabel });
                if (n.width) widths[col] = Number(n.width);
            }
            col += w;
        });
    };
    layout(t.columns, 0, start.c, 'table.columns', '');

    let r = start.r + (head ? D : 0);
    const first = r;
    for (const ctx of rowsFor(t)) {
        const strong = ctx.bloc && !ctx.comp;
        for (const leaf of leaves) {
            const v = resolve(leaf.node.source, ctx, leaf);
            put(r, leaf.col, { v, border: true, b: strong, align: NUMERIC.has(leaf.node.source) || String(v).length <= 3 ? 'center' : undefined });
        }
        r++;
    }
    const last = r - 1;
    if (t.kind !== 'bcc' && t.total?.on && leaves.length) {
        const lc = colIndex(t.total.col || 'A');
        for (const leaf of leaves) {
            const src = leaf.node.source;
            if (NUMERIC.has(src) && leaf.col !== lc) {
                const L = letter(leaf.col);
                let sum = 0;
                for (let k = first; k <= last; k++) sum += Number(cells.get(`${k}:${leaf.col}`)?.v) || 0;
                put(r, leaf.col, { v: sum, f: `=SUM(${L}${first}:${L}${last})`, b: true, fill: TOTAL_FILL, border: true, align: 'center' });
            } else if (leaf.col !== lc) {
                put(r, leaf.col, { v: '', fill: TOTAL_FILL, border: true });
            }
        }
        put(r, lc, { v: interp(t.total.label), b: true, fill: TOTAL_FILL, border: true });
        r++;
    }
    const tableEnd = r - 1;

    sheet.footer.forEach((it, i) => placeItem(it, parseCell(it.cell, tableEnd), `footer.${i}`));

    return { cells, covered, merges, widths, letters, maxRow, maxCol };
}

// ---------- modèles de départ, tirés des annexes MCCC actuelles ----------
const g = (label, children) => ({ label, children });
const c = (label, source = '', w = null) => ({ label, source, ...(w ? { width: w } : {}) });
const txt = (cell, text, span = 1, o = {}) => ({ kind: 'texte', cell, text, span, bold: true, ...o });
const fld = (cell, label, source, span = 1, valueSpan = 1, side = 'right') => ({ kind: 'champ', cell, label, source, span, valueSpan, side });

const volumes = () => g('Volumes horaires', [
    g('Présentiel', [c('CM', 'h.cm', 5), c('TD', 'h.td', 5), c('TP', 'h.tp', 5), c('Total présentiel', 'h.presentiel', 8)]),
    g('Distanciel', [c('CM', 'hd.cm', 5), c('TD', 'hd.td', 5), c('TP', 'hd.tp', 5), c('Total distanciel', 'hd.total', 8)]),
    c('Total horaire', 'h.total', 8), c('Travail étudiant (Stage, Projet, Autonomie…)', 'h.travail', 12),
]);
const sessions = () => [
    g('1ère session', [c('Contrôle continu intégral (CCi)', 'mccc.cci', 10), c('Contrôle continu (CC)', 'mccc.cc', 10), c('Contrôle terminal (CT)', 'mccc.ct', 10)]),
    g('2nde chance** (hors CCi*)', [
        g('Si CC <10 en 1ère session', [c('Sans TP en 1ère session', 'mccc.sc_lt10_sans_tp', 10), c('Avec TP en 1ère session', 'mccc.sc_lt10_avec_tp', 10)]),
        c('Si CC >= 10 en 1ère session', 'mccc.sc_ge10', 10), c('Cas 100%CT en 1ère session', 'mccc.sc_100ct', 10),
    ]),
];
const refSheet = () => ({
    title: 'ref. compétences',
    items: [
        txt('A1', 'ACCREDITATION {accreditation}', 4, { big: true }), txt('A2', 'RÉFÉRENTIEL DE COMPÉTENCES', 4, { big: true }), txt('A3', 'Année Universitaire {annee_univ}', 4),
        fld('B5', 'Type de formation :', 'formation.type', 2, 1), fld('B6', 'Intitulé de la mention (Spécialité pour le BUT) :', 'formation.mention', 2, 1),
        fld('B7', 'Intitulé du parcours (si existant) :', 'formation.parcours', 2, 1), fld('B11', 'Composante :', 'formation.composante', 2, 1),
        fld('B13', 'Site de formation :', 'formation.site', 2, 1),
    ],
    table: { kind: 'bcc', cell: 'A16', head: false, color: HEAD_FILL, repeat: false, total: { on: false, label: '', col: 'A' },
        columns: [c('Bloc', 'bcc.code', 8), c('Code', 'comp.code', 6), c('Intitulé', 'ref.libelle', 70)] },
    footer: [],
});

const PRESETS = {
    licence: { label: 'Licence — annexe MCCC', build: () => ({ sheets: [{
        title: 'modele',
        items: [
            txt('A1', 'ACCREDITATION {accreditation}', 30, { big: true }), txt('A2', 'MAQUETTE ET MODALITES DE CONTRÔLE DES CONNAISSANCES', 30, { big: true }),
            txt('A3', 'Année universitaire {annee_univ}', 30),
            fld('G5', 'Type de formation :', 'formation.type', 3, 3), fld('G6', 'Intitulé de la mention (Spécialité pour le BUT) :', 'formation.mention', 3, 13),
            fld('G7', 'Intitulé du parcours (si existant) :', 'formation.parcours', 3, 13), fld('G9', 'Année d\'études :', 'formation.annee_etude', 3, 3),
            fld('G11', 'Composante :', 'formation.composante', 3, 3), fld('G13', 'Site de formation :', 'formation.site', 3, 3),
            txt('B7', 'Régime d\'inscription :', 2),
            fld('E7', 'Formation initiale', 'regime.fi', 1, 1, 'left'), fld('E9', 'Formation continue', 'regime.fc', 1, 1, 'left'),
            fld('E11', 'Formation initiale en apprentissage', 'regime.app', 1, 1, 'left'), fld('E13', 'Formation continue en contrat de professionnalisation', 'regime.cp', 1, 1, 'left'),
        ],
        table: { kind: 'elp', cell: 'A15', head: true, color: HEAD_FILL, repeat: false, total: { on: true, label: 'Total {formation.annee_etude}', col: 'E' }, columns: [
            c('Semestre', 'semestre.code', 8),
            g('Unité d\'enseignement', [c('U.E.', 'ue.code', 7), c('Intitulé de l\'UE', 'ue.libelle', 24)]),
            g('Elément Constitutif (Enseignement)', [
                c('E.C.', 'ec.code', 7), c('Intitulé de l\'enseignement', 'ec.libelle', 28), c('Intitulé en anglais', 'ec.libelle_en', 22),
                c('Nom du responsable de l\'enseignement', 'ec.responsable', 16), c('Langue d\'enseignement', 'ec.langue', 10),
                c('Support en anglais O / N', 'ec.support_en', 8), c('Cours mutualisé O / N', 'ec.mutualise', 8),
                c('Type d\'enseignement', 'ec.type', 13), c('Compétence(s) mobilisée(s)', 'ec.competences', 12), c('ECTS', 'ec.ects', 6),
            ]),
            volumes(), ...sessions(),
        ] },
        footer: [
            txt('A+1', '* dans le cas du CCi, la seconde chance est intégrée au contrôle continu.', 10, { bold: false }),
            fld('L+1', 'Total Heures maquette :', 'total.heures', 2, 1), fld('L+2', 'Total Travail étudiant :', 'total.travail', 2, 1),
            fld('L+3', 'Total heures étudiants :', 'total.etudiant', 2, 1),
            fld('C+5', 'Responsable de mention :', 'resp.mention', 2, 4), txt('AA+5', 'Adopté en conseil de composante le :', 4),
            fld('C+6', 'Responsable de parcours (si existant) :', 'resp.parcours', 2, 4), txt('AA+6', 'Adopté en CFVU le :', 4),
        ],
    }, refSheet()] }) },
    but: { label: 'BUT — annexe MCCC', build: () => {
        const ep = (l) => g(l, [c('%', 'mccc.pct', 5), c('Nombre', 'mccc.nb', 7)]);
        return { sheets: [{
            title: 'modele',
            items: [
                fld('E1', 'DOMAINE :', 'formation.domaine', 6, 9), fld('E2', 'UFR/Ecole… :', 'formation.composante', 6, 9),
                fld('E3', 'SITES :', 'formation.site', 6, 9), fld('E4', 'SPECIALITE DE B.U.T. :', 'formation.mention', 6, 9),
                fld('E5', 'PARCOURS TYPE :', 'formation.parcours', 6, 9), fld('E6', 'ANNEE UNIVERSITAIRE :', 'annee_univ', 6, 9),
                fld('E7', 'SEMESTRE :', 'formation.semestre', 6, 9),
                txt('A9', 'Modalités d\'enseignement de la formation :', 5),
                fld('F9', 'Formation Initiale', 'regime.fi', 3, 1), fld('F11', 'Formation Continue', 'regime.fc', 3, 1),
                fld('F13', 'Apprentissage', 'regime.app', 3, 1), fld('F15', 'Contrat Professionnel', 'regime.cp', 3, 1),
            ],
            table: { kind: 'elp', cell: 'A17', head: true, color: HEAD_FILL, repeat: true, total: { on: true, label: 'Total Etudiant', col: 'C' }, columns: [
                g('Elément Constitutif (Enseignement)', [c('Code Apogée', 'ec.apogee', 11), c('E.C.', 'ec.code', 8), c('Intitulé', 'ec.libelle', 32)]),
                g('Volume horaire', [c('Vol. étud.', 'h.vol_etudiant', 7), c('CM', 'h.cm', 5), c('TD', 'h.td', 5), c('TP', 'h.tp', 5), c('H. Projet', 'h.projet', 7)]),
                g('Nb groupes', [c('CM', 'g.cm', 5), c('TD', 'g.td', 5), c('TP', 'g.tp', 5)]),
                g('Contrôle continu', [
                    g('Ressources', [g('TD / TP', [ep('Oral'), ep('Ecrit'), ep('Rapport'), ep('Autre évaluation')]), g('Epreuve promotion entière', [ep('Ecrit'), ep('Rapport')])]),
                    g('SAE', [g('IUT', [ep('Portfolio'), ep('Livrable'), ep('Rapport'), ep('Soutenance')]), g('Période en entreprise', [ep('Entreprise'), ep('Rapport'), ep('Soutenance')])]),
                ]),
                c('Coefficients', 'bcc.coeffs', 6),
            ] },
            footer: [txt('F+5', 'Date du vote en conseil de gestion :', 8), txt('F+7', 'Date du vote de la CFVU :', 8)],
        }] };
    } },
    master: { label: 'Master (MEEF) — annexe MCCC', build: () => ({ sheets: [{
        title: 'modele',
        items: [
            txt('A1', 'ACCREDITATION {accreditation}', 27, { big: true }), txt('A3', 'Année Universitaire {annee_univ}', 27),
            fld('G5', 'Type de formation :', 'formation.type', 3, 3), fld('G6', 'Intitulé de la mention (Spécialité pour le BUT) :', 'formation.mention', 3, 13),
            fld('G7', 'Intitulé du parcours (si existant) :', 'formation.parcours', 3, 13), fld('G9', 'Année d\'études :', 'formation.annee_etude', 3, 3),
            fld('G11', 'Composante :', 'formation.composante', 3, 3), fld('G13', 'Site de formation :', 'formation.site', 3, 3),
            txt('B7', 'Régime d\'inscription :', 1),
            fld('D7', 'Formation initiale', 'regime.fi', 1, 1, 'left'), fld('D9', 'Formation continue', 'regime.fc', 1, 1, 'left'),
            fld('D11', 'Formation initiale en apprentissage', 'regime.app', 1, 1, 'left'), fld('D13', 'Formation continue en contrat de professionnalisation', 'regime.cp', 1, 1, 'left'),
        ],
        table: { kind: 'elp', cell: 'A15', head: true, color: HEAD_FILL, repeat: false, total: { on: true, label: 'Total {formation.annee_etude}', col: 'D' }, columns: [
            g('Unité d\'enseignement', [c('U.E.', 'ue.code', 7), c('Intitulé de l\'UE', 'ue.libelle', 24)]),
            g('Elément Constitutif (Enseignement)', [
                c('E.C.', 'ec.code', 7), c('Intitulé de l\'enseignement', 'ec.libelle', 28), c('Intitulé de l\'enseignement en anglais', 'ec.libelle_en', 22),
                c('Référent EC', 'ec.responsable', 14), c('Type d\'enseignement (disciplinaire, …)', 'ec.type', 14),
                c('Langue EC', 'ec.langue', 9), c('Langue Support EC', 'ec.langue_support', 9), c('ECTS', 'ec.ects', 6),
            ]),
            volumes(), ...sessions(), c('Coefficients', 'bcc.coeffs', 6),
        ] },
        footer: [
            fld('D+6', 'Responsable de mention :', 'resp.mention', 1, 3), txt('X+6', 'Adopté en conseil de composante le :', 3),
            fld('D+7', 'Responsable de parcours (si existant) :', 'resp.parcours', 1, 3), txt('X+7', 'Adopté en CFVU le :', 3),
        ],
    }, refSheet()] }) },
};

// ---------- version simple : ce que règle le SES ----------
// Une disposition = un modèle de départ, des lignes de titre, des champs d'en-tête cochés, une liste de colonnes
// (cochées, dans l'ordre, renommables) et trois options. Le placement des cellules est automatique : les colonnes
// voisines d'un même groupe partagent un en-tête fusionné.
const SEP = ' › ';
const EXTRA_SKIP = new Set(['', 'mccc.pct', 'mccc.nb', 'bcc.code', 'bcc.libelle', 'comp.code', 'comp.libelle', 'ref.libelle']);
const FIELD_SKIP = new Set(['total.heures', 'total.travail', 'total.etudiant', 'date.conseil', 'date.cfvu', 'resp.mention', 'resp.parcours']);
const sourceLabel = Object.fromEntries(SOURCES.flatMap(([, items]) => items.map(([k, l]) => [k, l])));
const sourceGroup = Object.fromEntries(SOURCES.flatMap(([grp, items]) => items.map(([k]) => [k, grp])));
const leafWidth = (col) => (col.source === 'bcc.coeffs' ? BCC.length : 1);

function flatten(nodes, path = []) {
    return nodes.flatMap((n) => (n.children?.length
        ? flatten(n.children, [...path, n.label])
        : [{ source: n.source, label: n.label, group: path.join(SEP), on: true, ...(n.width ? { width: n.width } : {}) }]));
}

/** Modèle de départ (cf. PRESETS) ramené à la version simple. */
function simplify(key) {
    const [main, ...others] = PRESETS[key].build().sheets;
    const used = new Set(main.table.columns.length ? flatten(main.table.columns).map((c) => c.source) : []);
    const fieldItems = main.items.filter((it) => it.kind === 'champ');
    const usedFields = new Set(fieldItems.map((it) => it.source));
    return {
        preset: key,
        titles: main.items.filter((it) => it.kind === 'texte' && (parseCell(it.cell)?.r ?? 99) <= 3).map((it) => it.text).join('\n'),
        fields: [
            ...fieldItems.map((it) => ({ source: it.source, label: it.label, on: true })),
            ...FIELDS.filter(([k]) => !usedFields.has(k) && !FIELD_SKIP.has(k)).map(([k, l]) => ({ source: k, label: `${l} :`, on: false })),
        ],
        columns: [
            ...flatten(main.table.columns),
            ...SOURCES.flatMap(([grp, items]) => items.filter(([k]) => !used.has(k) && !EXTRA_SKIP.has(k)).map(([k, l]) => ({ source: k, label: l, group: '', on: false }))),
        ],
        total: { on: !!main.table.total?.on, label: main.table.total?.label ?? 'Total' },
        repeat: !!main.table.repeat,
        signatures: main.footer.length > 0,
        ref: others.some((sh) => sh.table.kind === 'bcc'),
    };
}

function toTree(cols, depth = 0) {
    const out = [];
    for (let i = 0; i < cols.length;) {
        const seg = cols[i].parts[depth];
        if (seg === undefined) { out.push(c(cols[i].label, cols[i].source, cols[i].width)); i++; continue; }
        let j = i;
        while (j < cols.length && cols[j].parts[depth] === seg) j++;
        out.push(g(seg, toTree(cols.slice(i, j), depth + 1)));
        i = j;
    }
    return out;
}

/** Version simple → onglets calculables par buildSheet (placement automatique). */
function compile(m) {
    const cols = m.columns.filter((col) => col.on).map((col) => ({ ...col, parts: col.group ? col.group.split(SEP) : [] }));
    const nb = Math.max(4, cols.reduce((t, col) => t + leafWidth(col), 0));
    const items = [];
    const titles = (m.titles ?? '').split('\n').map((t) => t.trim()).filter(Boolean);
    titles.forEach((t, i) => items.push(txt(`A${i + 1}`, t, nb, { big: i === 0 })));
    let r = titles.length + (titles.length ? 2 : 1);
    for (const f of m.fields.filter((x) => x.on)) items.push(fld(`A${r++}`, f.label, f.source, 3, 6));
    let labelCol = 1; let at = 1; let found = false;
    for (const col of cols) {
        if (!found && /libelle$/.test(col.source)) { labelCol = at; found = true; }
        at += leafWidth(col);
    }
    const last = letter(Math.max(1, nb - 3));
    const main = {
        title: 'MCCC',
        items,
        table: { kind: 'elp', cell: `A${r + 1}`, head: true, color: HEAD_FILL, repeat: m.repeat, total: { on: m.total.on, label: m.total.label, col: letter(labelCol) }, columns: toTree(cols) },
        footer: m.signatures ? [
            fld('B+2', 'Responsable de mention :', 'resp.mention', 2, 3), txt(`${last}+2`, 'Adopté en conseil de composante le :', 4),
            fld('B+3', 'Responsable de parcours (si existant) :', 'resp.parcours', 2, 3), txt(`${last}+3`, 'Adopté en CFVU le :', 4),
        ] : [],
    };
    return m.ref ? [main, { ...refSheet(), title: 'Référentiel de compétences' }] : [main];
}

// ---------- petits outils ----------
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
const setPath = (obj, path, v) => { const ks = path.split('.'); const k = ks.pop(); ks.reduce((o, x) => o[x], obj)[k] = v; };

// Données insérables dans un texte : le SES voit « [Année d’études] », le modèle garde « {formation.annee_etude} ».
const INSERTABLE = FIELDS.filter(([k]) => !k.startsWith('regime.')).map(([k, l]) => [k, l.replace(/ \(X\)$/, '')]);
const KEY_BY_LABEL = Object.fromEntries(INSERTABLE.map(([k, l]) => [l, k]));
const LABEL_BY_KEY = Object.fromEntries(INSERTABLE);
const toHuman = (s) => (s ?? '').replace(/\{([\w.]+)\}/g, (all, k) => (k in LABEL_BY_KEY ? `[${LABEL_BY_KEY[k]}]` : all));
const toCode = (s) => (s ?? '').replace(/\[([^\]]+)\]/g, (all, l) => (l in KEY_BY_LABEL ? `{${KEY_BY_LABEL[l]}}` : all));
const insertMenu = (target) => `<select class="fld xl-in xl-insert" data-insert="${target}" aria-label="Insérer une donnée">
    <option value="">+ Insérer une donnée</option>${INSERTABLE.map(([, l]) => `<option>${esc(l)}</option>`).join('')}</select>`;

export default class extends Controller {
    static values = { key: String, downloadUrl: String };

    connect() {
        this.storageKey = `oreof-proto:excel-layout:v2:${this.keyValue}`;
        try { this.model = JSON.parse(localStorage.getItem(this.storageKey)); } catch { this.model = null; }
        if (!this.model?.columns) this.model = simplify('licence');
        this.previewIndex = 0;
        this.handlers = {
            input: (e) => this.input(e), change: (e) => this.input(e), click: (e) => this.click(e),
            dragstart: (e) => this.dragStart(e), dragover: (e) => this.dragOver(e), dragleave: (e) => this.dragLeave(e),
            drop: (e) => this.drop(e), dragend: () => this.dragEnd(),
        };
        for (const [type, fn] of Object.entries(this.handlers)) this.element.addEventListener(type, fn);
        this.render();
    }

    disconnect() {
        for (const [type, fn] of Object.entries(this.handlers)) this.element.removeEventListener(type, fn);
    }

    save() { localStorage.setItem(this.storageKey, JSON.stringify(this.model)); }

    render() {
        const m = this.model;
        const fields = m.fields.map((f, i) => `
            <label class="xl-field ${f.on ? '' : 'xl-off'}">
                <input type="checkbox" data-bind="fields.${i}.on" ${f.on ? 'checked' : ''}>
                <input class="fld xl-in" data-bind="fields.${i}.label" value="${esc(f.label)}" aria-label="Libellé du champ">
            </label>`).join('');
        const cols = m.columns.map((col, i) => `
            <div class="xl-col ${col.on ? '' : 'xl-off'}" data-index="${i}">
                <span class="xl-handle" draggable="true" title="Glisser pour changer l’ordre">⠿</span>
                <input type="checkbox" data-bind="columns.${i}.on" ${col.on ? 'checked' : ''} aria-label="Exporter cette colonne">
                <span class="xl-letter" data-col-letter="${i}"></span>
                <input class="fld xl-in flex-1" data-bind="columns.${i}.label" value="${esc(col.label)}" aria-label="En-tête de la colonne">
                <span class="xl-group" title="${esc(sourceLabel[col.source] ?? '')}">${esc(col.group || sourceGroup[col.source] || '')}</span>
                <button type="button" class="xl-btn" data-op="move" data-index="${i}" data-dir="-1" title="Monter" aria-label="Monter">↑</button>
                <button type="button" class="xl-btn" data-op="move" data-index="${i}" data-dir="1" title="Descendre" aria-label="Descendre">↓</button>
            </div>`).join('');
        this.element.innerHTML = `
            <div class="xl-toolbar">
                <label class="xl-inline">Modèle
                    <select class="fld" data-preset>${Object.entries(PRESETS).map(([k, p]) => `<option value="${k}" ${k === m.preset ? 'selected' : ''}>${esc(p.label)}</option>`).join('')}</select>
                </label>
                <button type="button" class="xl-action" data-op="preset">Repartir de ce modèle</button>
                <span class="flex-1"></span>
                <button type="button" class="xl-action xl-primary" data-op="download">Télécharger un exemple (.xlsx)</button>
            </div>
            <div class="xl-body">
                <div class="xl-editor-col">
                    <section class="xl-box">
                        <h4>En-tête</h4>
                        <label class="xl-label">Titres (une ligne par titre)
                            <textarea class="fld xl-in w-full" rows="3" data-bind="titles" data-human>${esc(toHuman(m.titles))}</textarea>
                        </label>
                        <div class="xl-check"><span class="xl-hint flex-1">Les mots entre crochets, comme [Année universitaire], sont remplacés par la donnée de la formation.</span>${insertMenu('titles')}</div>
                        <div class="xl-label">Champs affichés</div>
                        <div class="xl-fields">${fields}</div>
                    </section>
                    <section class="xl-box">
                        <h4>Colonnes du tableau</h4>
                        <p class="xl-hint">Cochez les colonnes à exporter et glissez-les pour l’ordre. Les colonnes voisines d’un même groupe partagent un en-tête.</p>
                        <div class="xl-cols">${cols}</div>
                    </section>
                    <section class="xl-box">
                        <h4>Options</h4>
                        <label class="xl-check"><input type="checkbox" data-bind="total.on" ${m.total.on ? 'checked' : ''}> Ligne de total
                            <input class="fld xl-in" data-bind="total.label" data-human value="${esc(toHuman(m.total.label))}" aria-label="Libellé du total">
                            ${insertMenu('total.label')}</label>
                        <label class="xl-check"><input type="checkbox" data-bind="repeat" ${m.repeat ? 'checked' : ''}> Répéter semestre et UE sur chaque ligne</label>
                        <label class="xl-check"><input type="checkbox" data-bind="signatures" ${m.signatures ? 'checked' : ''}> Signatures et dates de vote en bas</label>
                        <label class="xl-check"><input type="checkbox" data-bind="ref" ${m.ref ? 'checked' : ''}> Onglet « Référentiel de compétences »</label>
                    </section>
                </div>
                <div class="xl-preview-col">
                    <div class="xl-preview-head"><span>Aperçu</span><span class="xl-hint">valeurs d’exemple</span><span class="flex-1"></span><span class="xl-sheets" data-sheets></span></div>
                    <div class="xl-preview" data-preview></div>
                </div>
            </div>`;
        this.renderPreview();
    }

    renderPreview() {
        const sheets = compile(this.model);
        this.previewIndex = Math.min(this.previewIndex, sheets.length - 1);
        this.element.querySelector('[data-sheets]').innerHTML = sheets.map((sh, i) => `<button type="button" class="xl-sheet ${i === this.previewIndex ? 'xl-sheet-current' : ''}" data-op="sheet" data-index="${i}">${esc(sh.title)}</button>`).join('');
        // lettre de chaque colonne cochée (le tableau commence en A)
        let at = 1;
        this.model.columns.forEach((col, i) => {
            const el = this.element.querySelector(`[data-col-letter="${i}"]`);
            if (!el) return;
            if (!col.on) { el.textContent = ''; return; }
            const w = leafWidth(col);
            el.textContent = w > 1 ? `${letter(at)}–${letter(at + w - 1)}` : letter(at);
            at += w;
        });
        const out = buildSheet(sheets[this.previewIndex]);
        const cols = out.maxCol + 1; const rows = out.maxRow + 1;
        const px = (col) => Math.round((out.widths[col] ?? 8.43) * 7 + 5);
        let html = `<table class="xl-grid"><colgroup><col style="width:34px">${Array.from({ length: cols }, (_, i) => `<col style="width:${px(i + 1)}px">`).join('')}</colgroup>`;
        html += `<thead><tr><th class="xl-corner"></th>${Array.from({ length: cols }, (_, i) => `<th>${letter(i + 1)}</th>`).join('')}</tr></thead><tbody>`;
        for (let r = 1; r <= rows; r++) {
            html += `<tr><th class="xl-rn">${r}</th>`;
            for (let col = 1; col <= cols; col++) {
                const k = `${r}:${col}`;
                if (out.covered.has(k)) continue;
                const cell = out.cells.get(k);
                if (!cell) { html += '<td></td>'; continue; }
                const style = [cell.fill ? `background:#${cell.fill}` : '', cell.size ? 'font-size:13px' : '', cell.align ? `text-align:${cell.align}` : ''].filter(Boolean).join(';');
                const cls = [cell.b ? 'xl-b' : '', cell.border ? 'xl-bd' : '', cell.wrap ? 'xl-wrapc' : ''].filter(Boolean).join(' ');
                html += `<td${cell.rs > 1 ? ` rowspan="${cell.rs}"` : ''}${cell.cs > 1 ? ` colspan="${cell.cs}"` : ''} class="${cls}" style="${style}" title="${letter(col)}${r}">${esc(cell.v)}</td>`;
            }
            html += '</tr>';
        }
        this.element.querySelector('[data-preview]').innerHTML = `${html}</tbody></table>`;
    }

    input(e) {
        const el = e.target;
        if (el.dataset?.insert !== undefined) { if (e.type === 'change') this.insert(el); return; }
        if (!el.dataset?.bind) return;
        if (e.type === 'change' && el.type !== 'checkbox') return;
        let v = el.type === 'checkbox' ? el.checked : el.value;
        if (el.dataset.human !== undefined) v = toCode(v);
        setPath(this.model, el.dataset.bind, v);
        if (el.type === 'checkbox') el.closest('.xl-col, .xl-field')?.classList.toggle('xl-off', !el.checked);
        this.save();
        this.renderPreview();
    }

    /** Menu « + Insérer une donnée » : ajoute « [Libellé] » au curseur du champ visé. */
    insert(select) {
        const label = select.value;
        select.value = '';
        const field = this.element.querySelector(`[data-bind="${select.dataset.insert}"]`);
        if (!label || !field) return;
        const token = `[${label}]`;
        const start = field.selectionStart ?? field.value.length;
        const end = field.selectionEnd ?? start;
        field.value = field.value.slice(0, start) + token + field.value.slice(end);
        field.focus();
        field.setSelectionRange(start + token.length, start + token.length);
        field.dispatchEvent(new Event('input', { bubbles: true }));
    }

    click(e) {
        const b = e.target.closest('[data-op]');
        if (!b) return;
        switch (b.dataset.op) {
            case 'preset': {
                const key = this.element.querySelector('[data-preset]').value;
                if (!confirm(`Repartir du modèle « ${PRESETS[key].label} » ? Vos réglages seront remplacés.`)) return;
                this.model = simplify(key); this.previewIndex = 0; break;
            }
            case 'sheet': this.previewIndex = Number(b.dataset.index); this.renderPreview(); return;
            case 'move': this.moveColumn(Number(b.dataset.index), Number(b.dataset.index) + Number(b.dataset.dir)); return;
            case 'download': this.download(); return;
            default: return;
        }
        this.save();
        this.render();
    }

    moveColumn(from, to) {
        const cols = this.model.columns;
        if (to < 0 || to >= cols.length || to === from) return;
        const [col] = cols.splice(from, 1);
        cols.splice(to, 0, col);
        this.save();
        this.render();
        this.element.querySelector(`.xl-col[data-index="${to}"] .xl-handle`)?.scrollIntoView({ block: 'nearest' });
    }

    // ---------- glisser-déposer des colonnes ----------
    dragStart(e) {
        const row = e.target.closest?.('.xl-col');
        if (!row || !e.target.classList.contains('xl-handle')) return;
        this.dragFrom = Number(row.dataset.index);
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', String(this.dragFrom));
        e.dataTransfer.setDragImage(row, 12, 12);
        row.classList.add('xl-dragging');
    }

    dragOver(e) {
        const row = e.target.closest?.('.xl-col');
        if (this.dragFrom === undefined || !row) return;
        e.preventDefault();
        const after = e.clientY > row.getBoundingClientRect().top + row.offsetHeight / 2;
        this.dragLeave();
        row.classList.add(after ? 'xl-drop-after' : 'xl-drop-before');
    }

    dragLeave() {
        for (const el of this.element.querySelectorAll('.xl-drop-before, .xl-drop-after')) el.classList.remove('xl-drop-before', 'xl-drop-after');
    }

    drop(e) {
        const row = e.target.closest?.('.xl-col');
        if (this.dragFrom === undefined || !row) return;
        e.preventDefault();
        let to = Number(row.dataset.index) + (row.classList.contains('xl-drop-after') ? 1 : 0);
        if (to > this.dragFrom) to--;
        const from = this.dragFrom;
        this.dragEnd();
        this.moveColumn(from, to);
    }

    dragEnd() {
        this.dragFrom = undefined;
        this.dragLeave();
        this.element.querySelector('.xl-dragging')?.classList.remove('xl-dragging');
    }

    async download() {
        const sheets = compile(this.model).map((sheet) => {
            const out = buildSheet(sheet);
            const cells = [];
            for (const [k, cell] of out.cells) {
                const [r, col] = k.split(':').map(Number);
                cells.push({ a: `${letter(col)}${r}`, v: cell.v === '' ? null : cell.v, f: cell.f ?? null, b: !!cell.b, size: cell.size ?? null, fill: cell.fill ?? null, align: cell.align ?? null, wrap: !!cell.wrap, border: !!cell.border });
            }
            return { title: sheet.title, cells, merges: out.merges, widths: Object.fromEntries(Object.entries(out.widths).map(([col, w]) => [letter(Number(col)), w])) };
        });
        const res = await fetch(this.downloadUrlValue, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }, body: JSON.stringify({ sheets }) });
        if (!res.ok) { alert('L’exemple n’a pas pu être produit.'); return; }
        const url = URL.createObjectURL(await res.blob());
        const a = Object.assign(document.createElement('a'), { href: url, download: 'exemple-export.xlsx' });
        document.body.append(a); a.click(); a.remove();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    }
}
