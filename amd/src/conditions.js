// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * The view editor's conditions (N9): nested sets and lines, their names, the sample behind each count, and
 * exporting and importing views.
 *
 * The server draws the editor and owns every rule (what a tree may hold, what it matches, how it reads). This
 * module holds the tree the server last sent (data-tree), changes it at the place a control names (data-path),
 * and saves the whole tree; the reply redraws the editor and the list behind it. It never works out a count, a
 * sentence or a match itself.
 *
 * @module     block_le_hub_dashboard/conditions
 * @copyright  2026 Pierre Camaly de Brosses - University of Exeter
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Notification from 'core/notification';
import {getString} from 'core/str';
import Pending from 'core/pending';
import {attach as attachPickers, get as getPicker} from 'block_le_hub_dashboard/catpicker';

const COMPONENT = 'block_le_hub_dashboard';

const SELECTORS = {
    editor: '[data-region="hub-editor"]',
    conditions: '[data-region="hub-editor-conditions"]',
    node: '[data-region="hub-cond"]',
    lead: '[data-region="hub-cond-lead"]',
    sample: '[data-region="hub-cond-sample"]',
    count: '[data-action="cond-sample"]',
    picker: '[data-region="hub-dept-picker"]',
    catpicker: '[data-region="hub-catpicker"]',
    naming: '[data-action="cond-name"]',
    sentence: '[data-region="hub-editor-sentence"]',
    sentenceFull: '[data-region="hub-editor-sentence-full"]',
    transfer: '[data-region="hub-transfer"]',
    transferTitle: '[data-region="hub-transfer-title"]',
    exportPanel: '[data-region="hub-transfer-export"]',
    importPanel: '[data-region="hub-transfer-import"]',
    exportText: '[data-region="hub-export-text"]',
    download: '[data-region="hub-export-download"]',
    importText: '[data-region="hub-import-text"]',
    confirm: '[data-action="import-confirm"]',
    report: '[data-region="hub-import-report"]',
    reportList: '[data-region="hub-import-report-list"]',
};

/** How long the editor waits after typing in a line before saving. */
const SAVE_DELAY = 500;
/** How long the pointer rests on a count before its sample is fetched. */
const HOVER_DELAY = 250;
/** The year lines; a new one starts on the current year, so it matches something. */
const YEARS = ['catyear', 'dateyear'];

/**
 * The path of a set's item.
 *
 * @param {string} set The set's path ("" for the view's own set).
 * @param {number} index
 * @returns {string}
 */
const childPath = (set, index) => (set === '' ? `${index}` : `${set}.${index}`);

/**
 * A selector for a control of the node at a path. A set's own controls come before its items', so the first
 * match is the set's.
 *
 * @param {string} path
 * @param {string} action
 * @returns {string}
 */
const control = (path, action) => `${SELECTORS.node}[data-path="${path}"] [data-action="${action}"]`;

/**
 * The conditions of one hub block's view editor.
 */
export class Conditions {
    /**
     * @param {Object} hub The page's Hub: root, state, load(), wait(), settle().
     */
    constructor(hub) {
        this.hub = hub;
        this.root = hub.root;
        this.tree = null;
        this.textTimer = null;
        // The line being typed in, while its save waits: {path, value}.
        this.typing = null;
        // The department picker's job: {set, index} for a new line, {path} for a line being changed.
        this.picking = null;
        this.pickerOpener = null;
        // The open sample: {button, pinned}.
        this.sample = null;
        this.sampleSeq = 0;
        this.hoverTimer = null;
        this.samples = new Map();
        this.full = false;
        this.report = null;
        this.downloadUrl = null;
        this.root.addEventListener('mouseover', e => this.hover(e, true));
        this.root.addEventListener('mouseout', e => this.hover(e, false));
        this.root.addEventListener('focusin', e => this.focusin(e));
        this.root.addEventListener('focusout', e => this.focusout(e));
    }

    /**
     * The editor panel, when it has been fetched.
     *
     * @returns {HTMLElement|null}
     */
    get editor() {
        return this.root.querySelector(SELECTORS.editor);
    }

    /**
     * A freshly drawn editor is in place: take its tree, and put back what this module keeps across a redraw
     * (text still being typed, which sentence shows, the last import check).
     */
    reset() {
        const editor = this.editor;
        if (!editor) {
            return;
        }
        attachPickers(editor);
        this.samples.clear();
        this.sample = null;
        this.picking = null;
        if (this.typing) {
            // A save is still waiting on what was typed after this redraw was asked for: keep it.
            const input = editor.querySelector(control(this.typing.path, 'cond-text'));
            if (input) {
                input.value = this.typing.value;
            }
        } else {
            this.tree = this.read();
        }
        this.showLogic();
        this.showReport();
    }

    /**
     * The tree the server drew the editor from.
     *
     * @returns {Object|null}
     */
    read() {
        const holder = this.root.querySelector(SELECTORS.conditions);
        try {
            return holder ? JSON.parse(holder.dataset.tree) : null;
        } catch (e) {
            return null;
        }
    }

    /**
     * The node at a path.
     *
     * @param {string} path
     * @returns {Object|null}
     */
    at(path) {
        if (!this.tree) {
            this.tree = this.read();
        }
        let node = this.tree;
        if (path !== '') {
            path.split('.').forEach(i => {
                node = node && node.items ? node.items[parseInt(i, 10)] : null;
            });
        }
        return node || null;
    }

    /**
     * The path a control belongs to.
     *
     * @param {Element} target
     * @returns {string|null}
     */
    pathOf(target) {
        const node = target.closest(SELECTORS.node);
        return node ? node.dataset.path : null;
    }

    /**
     * Saves the tree; the reply redraws the editor and the list. A refused tree (too deep, too many lines, a code
     * no module has) leaves the server's tree standing, with the reason shown in the editor.
     *
     * @param {string|null} focus A selector to focus in the redrawn editor.
     * @returns {Promise<boolean>}
     */
    async save(focus = null) {
        clearTimeout(this.textTimer);
        this.typing = null;
        this.hub.settle('save');
        this.closeSample();
        const ok = await this.hub.load(`${COMPONENT}_save_view`, {action: 'conditions', viewid: this.hub.state.viewid,
            rules: JSON.stringify(this.tree)}, focus);
        if (!ok) {
            this.tree = this.read();
        }
        const focused = document.activeElement;
        if (focused && focused.matches && focused.matches('[data-action="cond-text"]')) {
            // Typing goes on where it left off.
            focused.setSelectionRange(focused.value.length, focused.value.length);
        }
        return ok;
    }

    // --- Events, handed over by hub.js -------------------------------------------------------------------------

    /**
     * A click on one of the editor's controls.
     *
     * @param {Event} e
     * @param {HTMLElement} target The control (it has a data-action).
     * @returns {boolean} Whether the click was this module's.
     */
    click(e, target) {
        const path = this.pathOf(target);
        const handlers = {
            'cond-addset': () => this.addSet(path),
            'cond-remove': () => this.remove(path),
            'cond-rename': () => this.rename(target),
            'cond-pick': () => this.openPicker({path}, target),
            'cond-sample': () => this.clickSample(target),
            'picker-done': () => this.pickerDone(),
            'picker-cancel': () => this.closePicker(),
            'toggle-logic': () => {
                this.full = !this.full;
                this.showLogic();
            },
            'export-view': () => this.export(this.hub.state.viewid, target),
            'export-all': () => this.export(0, target),
            'import-open': () => this.openImport(target),
            'import-check': () => this.check(),
            'import-confirm': () => this.import(),
            'transfer-close': () => this.closeTransfer(),
        };
        if (!handlers[target.dataset.action]) {
            return false;
        }
        handlers[target.dataset.action]();
        return true;
    }

    /**
     * A change in one of the editor's controls.
     *
     * @param {Event} e
     * @returns {boolean} Whether the change was this module's.
     */
    change(e) {
        const target = e.target;
        const action = target.dataset.action;
        const path = this.pathOf(target);
        const node = path === null ? null : this.at(path);
        if (action === 'import-file') {
            this.readFile(target);
            return true;
        }
        if (!node) {
            return false;
        }
        if (action === 'cond-must') {
            node.not = target.value === '1';
            this.save(control(path, 'cond-must'));
        } else if (action === 'cond-op') {
            node.op = target.value === 'all' ? 'all' : 'any';
            this.save(control(path, 'cond-op'));
        } else if (action === 'cond-add') {
            this.addLine(path, target.value, target);
        } else if (action === 'cond-year') {
            const line = target.closest(SELECTORS.node);
            node.values = Array.from(line.querySelectorAll('[data-action="cond-year"]:checked'))
                .map(box => (box.value === 'current' ? 'current' : parseInt(box.value, 10)));
            this.save(`${control(path, 'cond-year')}[value="${target.value}"]`);
        } else {
            return false;
        }
        return true;
    }

    /**
     * Typing in a code or module line: saved once the typing pauses.
     *
     * @param {Event} e
     * @returns {boolean} Whether the input was this module's.
     */
    input(e) {
        const target = e.target;
        if (target.dataset.action !== 'cond-text') {
            return false;
        }
        const path = this.pathOf(target);
        const node = this.at(path);
        if (!node) {
            return true;
        }
        const value = target.value.trim();
        node.values = value === '' ? [] : [value];
        this.typing = {path, value: target.value};
        clearTimeout(this.textTimer);
        this.hub.wait('save');
        this.textTimer = setTimeout(() => this.save(control(path, 'cond-text')), SAVE_DELAY);
        return true;
    }

    /**
     * Keys: Enter saves what is typed, Escape closes the innermost thing open (a name being typed, the sample,
     * the department picker) and leaves the editor open.
     *
     * @param {KeyboardEvent} e
     * @returns {boolean} Whether the key was this module's.
     */
    keydown(e) {
        const target = e.target;
        const action = target.dataset ? target.dataset.action : '';
        if (action === 'cond-name') {
            if (e.key === 'Enter') {
                e.preventDefault();
                this.named(target, true);
                return true;
            } else if (e.key === 'Escape') {
                e.preventDefault();
                this.named(target, false);
                return true;
            }
            return false;
        }
        if (e.key === 'Enter' && action === 'cond-text') {
            e.preventDefault();
            if (this.typing) {
                this.save(control(this.typing.path, 'cond-text'));
            }
            return true;
        }
        const picker = this.root.querySelector(SELECTORS.picker);
        if (picker && !picker.hidden) {
            if (e.key === 'Escape') {
                e.preventDefault();
                this.closePicker();
                return true;
            } else if (e.key === 'Tab') {
                this.trap(e, picker);
                return true;
            }
            return false;
        }
        if (e.key === 'Escape' && this.sample) {
            e.preventDefault();
            this.closeSample();
            return true;
        }
        return false;
    }

    /**
     * Keeps Tab inside an open dialog.
     *
     * @param {KeyboardEvent} e
     * @param {HTMLElement} dialog
     */
    trap(e, dialog) {
        const stops = Array.from(dialog.querySelectorAll('input, button, select, a[href]'))
            .filter(el => !el.disabled && !el.closest('[hidden]'));
        if (!stops.length) {
            return;
        }
        const first = stops[0];
        const last = stops[stops.length - 1];
        if (e.shiftKey && document.activeElement === first) {
            e.preventDefault();
            last.focus();
        } else if (!e.shiftKey && document.activeElement === last) {
            e.preventDefault();
            first.focus();
        }
    }

    // --- The tree ----------------------------------------------------------------------------------------------

    /**
     * Adds a line to a set. A department line is picked first and added when the picker is done.
     *
     * @param {string} set The set's path.
     * @param {string} type
     * @param {HTMLSelectElement} select The "+ Condition" list.
     */
    addLine(set, type, select) {
        const node = this.at(set);
        select.value = '';
        if (!type || !node || !node.items) {
            return;
        }
        if (type === 'dept') {
            this.openPicker({set}, select);
            return;
        }
        node.items.push({type, not: false, name: '', values: YEARS.includes(type) ? ['current'] : []});
        const path = childPath(set, node.items.length - 1);
        this.save(YEARS.includes(type) ? control(path, 'cond-year') : control(path, 'cond-text'));
    }

    /**
     * Adds a set inside a set. It starts the other way round from the set it sits in: a set that only repeats
     * its parent's "any" or "all" changes nothing.
     *
     * @param {string} set The set's path.
     */
    addSet(set) {
        const node = this.at(set);
        if (!node || !node.items) {
            return;
        }
        node.items.push({op: node.op === 'all' ? 'any' : 'all', not: false, name: '', items: []});
        this.save(control(childPath(set, node.items.length - 1), 'cond-add'));
    }

    /**
     * Removes a line or a set, with what it holds.
     *
     * @param {string} path
     */
    remove(path) {
        const cut = path.lastIndexOf('.');
        const set = cut < 0 ? '' : path.slice(0, cut);
        const node = this.at(set);
        if (!node || !node.items) {
            return;
        }
        node.items.splice(parseInt(path.slice(cut + 1), 10), 1);
        this.save(control(set, 'cond-add'));
    }

    // --- Names (N6) --------------------------------------------------------------------------------------------

    /**
     * Opens a name box on a line or set, in place.
     *
     * @param {HTMLElement} button The Rename button.
     */
    async rename(button) {
        const el = button.closest(SELECTORS.node);
        const node = this.at(el.dataset.path);
        if (!node || el.querySelector(`:scope > * ${SELECTORS.naming}, :scope > ${SELECTORS.naming}`)) {
            return;
        }
        const input = document.createElement('input');
        input.type = 'text';
        input.className = 'form-control form-control-sm hub-cond-rename';
        input.maxLength = 100;
        input.value = node.name || '';
        input.dataset.action = 'cond-name';
        input.dataset.path = el.dataset.path;
        input.setAttribute('aria-label', await getString('cond_name_label', COMPONENT, el.dataset.title));
        const head = el.dataset.kind === 'set' ? el.querySelector(':scope > legend') : el.querySelector('.hub-cond-body');
        const lead = head.querySelector(SELECTORS.lead);
        if (lead) {
            lead.hidden = true;
        }
        head.insertBefore(input, head.firstChild);
        input.focus();
        input.select();
    }

    /**
     * A name box is finished with: saved (an empty name brings the line's own wording back) or put away.
     *
     * @param {HTMLInputElement} input
     * @param {boolean} keep Whether to save what it holds.
     */
    named(input, keep) {
        if (input.dataset.done) {
            return;
        }
        input.dataset.done = '1';
        const path = input.dataset.path;
        const node = this.at(path);
        const name = input.value.trim();
        if (keep && node && name !== (node.name || '')) {
            node.name = name;
            this.save(control(path, 'cond-rename'));
            return;
        }
        const head = input.parentNode;
        const lead = head.querySelector(SELECTORS.lead);
        if (lead) {
            lead.hidden = false;
        }
        const refocus = document.activeElement === input;
        input.remove();
        const button = this.root.querySelector(control(path, 'cond-rename'));
        if (refocus && button) {
            button.focus();
        }
    }

    // --- The department picker ---------------------------------------------------------------------------------

    /**
     * Opens the department picker for a new line or one being changed.
     *
     * @param {Object} job {set} for a new line in that set, {path} for the line to change.
     * @param {HTMLElement} opener What to focus when the picker closes without a save.
     */
    openPicker(job, opener) {
        const dialog = this.root.querySelector(SELECTORS.picker);
        const picker = dialog ? getPicker(dialog.querySelector(SELECTORS.catpicker)) : null;
        if (!picker) {
            return;
        }
        this.closeSample();
        const line = job.path !== undefined ? this.at(job.path) : null;
        picker.set(line ? line.values : []);
        this.picking = job;
        this.pickerOpener = opener;
        dialog.hidden = false;
        (dialog.querySelector('[data-action="catpicker-search"]') || dialog).focus();
    }

    /**
     * Closes the department picker and saves nothing.
     */
    closePicker() {
        const dialog = this.root.querySelector(SELECTORS.picker);
        if (dialog) {
            dialog.hidden = true;
        }
        this.picking = null;
        if (this.pickerOpener && this.root.contains(this.pickerOpener)) {
            this.pickerOpener.focus();
        }
    }

    /**
     * The picker's Done: the ticked departments become the line's (the server keeps the fewest that cover them).
     */
    pickerDone() {
        const dialog = this.root.querySelector(SELECTORS.picker);
        const picker = dialog ? getPicker(dialog.querySelector(SELECTORS.catpicker)) : null;
        const job = this.picking;
        if (!picker || !job) {
            return;
        }
        const ids = picker.ticked();
        if (job.path !== undefined) {
            const line = this.at(job.path);
            line.values = ids;
            delete line.missing;
            dialog.hidden = true;
            this.save(control(job.path, 'cond-pick'));
        } else if (ids.length) {
            const set = this.at(job.set);
            set.items.push({type: 'dept', not: false, name: '', values: ids});
            dialog.hidden = true;
            this.save(control(childPath(job.set, set.items.length - 1), 'cond-pick'));
        } else {
            // Nothing ticked for a new line: there is no line to add.
            this.closePicker();
        }
    }

    // --- Samples (N7) ------------------------------------------------------------------------------------------

    /**
     * The pointer came onto or left a count.
     *
     * @param {MouseEvent} e
     * @param {boolean} over
     */
    hover(e, over) {
        const button = e.target.closest && e.target.closest(SELECTORS.count);
        if (!button || (e.relatedTarget && button.contains(e.relatedTarget))) {
            return;
        }
        clearTimeout(this.hoverTimer);
        if (over) {
            this.hoverTimer = setTimeout(() => this.openSample(button, false), HOVER_DELAY);
        } else if (this.sample && this.sample.button === button && !this.sample.pinned
                && document.activeElement !== button) {
            this.closeSample();
        }
    }

    /**
     * Keyboard focus on a count opens its sample.
     *
     * @param {FocusEvent} e
     */
    focusin(e) {
        const button = e.target.closest && e.target.closest(SELECTORS.count);
        if (button && !(this.sample && this.sample.button === button)) {
            this.openSample(button, false);
        }
    }

    /**
     * Focus leaving a count closes its sample; focus leaving a name box saves the name.
     *
     * @param {FocusEvent} e
     */
    focusout(e) {
        if (!e.target.closest) {
            return;
        }
        if (e.target.matches(SELECTORS.naming)) {
            this.named(e.target, true);
        } else if (this.sample && e.target.closest(SELECTORS.count) === this.sample.button) {
            this.closeSample();
        }
    }

    /**
     * A click or tap on a count: opens its sample to stay, or closes the one that was opened to stay.
     *
     * @param {HTMLElement} button
     */
    clickSample(button) {
        if (this.sample && this.sample.button === button && this.sample.pinned) {
            this.closeSample();
        } else {
            this.openSample(button, true);
        }
    }

    /**
     * Shows a sample of the modules one line or set selects on its own, under its count.
     *
     * @param {HTMLElement} button The count.
     * @param {boolean} pinned Whether it stays when the pointer leaves.
     */
    async openSample(button, pinned) {
        const box = this.root.querySelector(SELECTORS.sample);
        const el = button.closest(SELECTORS.node);
        if (!box || !el || !this.root.contains(button)) {
            return;
        }
        if (this.sample && this.sample.button === button) {
            this.sample.pinned = this.sample.pinned || pinned;
            return;
        }
        this.closeSample();
        const seq = ++this.sampleSeq;
        this.sample = {button, pinned};
        button.setAttribute('aria-expanded', 'true');
        const path = el.dataset.path;
        const pending = new Pending(`${COMPONENT}/sample`);
        try {
            if (!this.samples.has(path)) {
                const [result] = Ajax.call([{methodname: `${COMPONENT}_sample`,
                    args: {viewid: this.hub.state.viewid, path}}]);
                this.samples.set(path, await result);
            }
            const found = this.samples.get(path);
            const title = await getString('cond_sample_title', COMPONENT, el.dataset.title);
            const more = found.more ? await getString('cond_sample_more', COMPONENT, found.more) : '';
            const none = found.count ? '' : await getString('cond_sample_none', COMPONENT);
            if (seq !== this.sampleSeq || !this.sample) {
                return;
            }
            box.textContent = '';
            const heading = document.createElement('div');
            heading.className = 'hub-sample-title';
            heading.textContent = title;
            const codes = document.createElement('div');
            codes.className = 'hub-sample-codes';
            codes.dataset.region = 'hub-sample-codes';
            codes.textContent = found.count ? found.codes.join(', ') : none;
            box.append(heading, codes);
            if (more) {
                const rest = document.createElement('div');
                rest.className = 'hub-sample-more';
                rest.textContent = more;
                box.appendChild(rest);
            }
            box.hidden = false;
            this.place(box, button);
        } catch (error) {
            this.closeSample();
            Notification.exception(error);
        } finally {
            pending.resolve();
        }
    }

    /**
     * Puts the sample under its count, inside the column that holds both.
     *
     * @param {HTMLElement} box
     * @param {HTMLElement} button
     */
    place(box, button) {
        const column = box.offsetParent || box.parentNode;
        const within = column.getBoundingClientRect();
        const at = button.getBoundingClientRect();
        box.style.top = `${at.bottom - within.top + column.scrollTop + 4}px`;
        const left = at.right - within.left - box.offsetWidth;
        box.style.left = `${Math.max(0, left)}px`;
    }

    /**
     * Closes the sample.
     */
    closeSample() {
        clearTimeout(this.hoverTimer);
        this.sampleSeq++;
        if (this.sample) {
            this.sample.button.setAttribute('aria-expanded', 'false');
            this.sample = null;
        }
        const box = this.root.querySelector(SELECTORS.sample);
        if (box) {
            box.hidden = true;
            box.textContent = '';
        }
    }

    // --- The sentence (N6) -------------------------------------------------------------------------------------

    /**
     * Shows the sentence with names standing for their lines, or with the full logic.
     */
    showLogic() {
        const editor = this.editor;
        const button = editor ? editor.querySelector('[data-action="toggle-logic"]') : null;
        if (!button) {
            return;
        }
        editor.querySelector(SELECTORS.sentence).hidden = this.full;
        editor.querySelector(SELECTORS.sentenceFull).hidden = !this.full;
        button.setAttribute('aria-pressed', this.full ? 'true' : 'false');
        button.textContent = this.full ? button.dataset.names : button.dataset.full;
    }

    // --- Export and import (N8) --------------------------------------------------------------------------------

    /**
     * Shows one of the export and import panels, or neither.
     *
     * @param {string|null} which "export", "import" or null.
     * @param {string} title
     */
    showTransfer(which, title = '') {
        const editor = this.editor;
        editor.querySelector(SELECTORS.transfer).hidden = !which;
        editor.querySelector(SELECTORS.exportPanel).hidden = which !== 'export';
        editor.querySelector(SELECTORS.importPanel).hidden = which !== 'import';
        const heading = editor.querySelector(SELECTORS.transferTitle);
        heading.textContent = title;
        if (which) {
            heading.focus();
        }
    }

    /**
     * Shows one view, or every view of the user's, as a file to download or copy.
     *
     * @param {number} viewid The view, or 0 for all of them.
     * @param {HTMLElement} opener
     */
    async export(viewid, opener) {
        const pending = new Pending(`${COMPONENT}/export`);
        try {
            const [result] = Ajax.call([{methodname: `${COMPONENT}_export_views`, args: {viewid}}]);
            const file = await result;
            const editor = this.editor;
            this.transferOpener = opener;
            editor.querySelector(SELECTORS.exportText).value = file.json;
            if (this.downloadUrl) {
                URL.revokeObjectURL(this.downloadUrl);
            }
            this.downloadUrl = URL.createObjectURL(new Blob([file.json], {type: 'application/json'}));
            const link = editor.querySelector(SELECTORS.download);
            link.href = this.downloadUrl;
            link.download = file.filename;
            this.showTransfer('export', opener.textContent.trim());
        } catch (error) {
            Notification.exception(error);
        } finally {
            pending.resolve();
        }
    }

    /**
     * Opens the import panel.
     *
     * @param {HTMLElement} opener
     */
    openImport(opener) {
        this.transferOpener = opener;
        this.report = null;
        this.showReport();
        this.editor.querySelector(SELECTORS.confirm).hidden = true;
        this.showTransfer('import', opener.textContent.trim());
    }

    /**
     * Closes the export or import panel.
     */
    closeTransfer() {
        this.showTransfer(null);
        if (this.transferOpener && this.root.contains(this.transferOpener)) {
            this.transferOpener.focus();
        }
    }

    /**
     * A file was chosen: its text goes in the box and is checked.
     *
     * @param {HTMLInputElement} input
     */
    readFile(input) {
        const file = input.files && input.files[0];
        if (!file) {
            return;
        }
        const pending = new Pending(`${COMPONENT}/readfile`);
        file.text().then(text => {
            this.editor.querySelector(SELECTORS.importText).value = text;
            return this.check();
        }).catch(Notification.exception).finally(() => pending.resolve());
    }

    /**
     * Checks the file in the box against this site and says what would come in; nothing is saved.
     */
    async check() {
        const editor = this.editor;
        const json = editor.querySelector(SELECTORS.importText).value;
        if (json.trim() === '') {
            return;
        }
        const pending = new Pending(`${COMPONENT}/check`);
        try {
            const [result] = Ajax.call([{methodname: `${COMPONENT}_import_view`, args: {json, confirm: false}}]);
            const reply = await result;
            this.report = reply.report;
            this.showReport();
            const confirm = editor.querySelector(SELECTORS.confirm);
            confirm.hidden = !reply.ok;
            if (reply.ok) {
                confirm.focus();
            }
        } catch (error) {
            Notification.exception(error);
        } finally {
            pending.resolve();
        }
    }

    /**
     * Saves the checked file as a new view and opens it; the check's report stays on show.
     */
    async import() {
        const json = this.editor.querySelector(SELECTORS.importText).value;
        const ok = await this.hub.load(`${COMPONENT}_import_view`, {json, confirm: true}, '[data-action="view-name"]');
        if (!ok) {
            this.report = null;
            this.showReport();
        }
    }

    /**
     * Draws the last import check, or hides it.
     */
    showReport() {
        const editor = this.editor;
        const box = editor ? editor.querySelector(SELECTORS.report) : null;
        if (!box) {
            return;
        }
        const list = box.querySelector(SELECTORS.reportList);
        list.textContent = '';
        (this.report || []).forEach(line => {
            const item = document.createElement('li');
            item.className = `hub-report-item hub-report-item--${line.status}`;
            item.dataset.status = line.status;
            item.textContent = line.text;
            list.appendChild(item);
        });
        box.hidden = !(this.report && this.report.length);
    }
}
