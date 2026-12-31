import { defineStore } from 'pinia';

/**
 * FR-11 — the live list (S07 step 9). T-02 deltas {op: add|remove|patch}
 * PATCH ROWS IN PLACE immediately; RE-ORDERING is BATCHED EVERY 5 s, and
 * while the user's pointer is inside the list the batch does NOT apply —
 * a "list updated — resort" affordance shows instead (no rug-pulls
 * mid-click; B12-A01 AC-04's exact bar). New rows entering slide in with a
 * 300 ms highlight; leaving rows fade + collapse (150 ms) — both suppressed
 * under prefers-reduced-motion (the components read `entering`/`leaving`).
 *
 * SABOTAGE #6's TARGET: bypass the batcher (apply resorts the moment a
 * delta lands) and inbox-live-list.spec.ts goes red on exactly the
 * affordance + rows-never-move-under-pointer assertions.
 *
 * FR-13/EC-02: selection lives HERE by ticket id — it survives resorts by
 * construction (ids don't move), and a selected id whose row LEAVES the
 * view moves to the "no longer in view" tray on the bulk bar (EC-02) until
 * deselected or executed (the T-05 drift report stays the server truth).
 *
 * EC-09: a `view_removed` push for the current view → onViewRemoved fires
 * (the pane toasts and falls back to My Open; deep links to it do the same).
 */

export type ListRow = Record<string, unknown> & {
    ticket_id: string;
    conversation_id: string;
    sort_key?: number;
    unread?: number;
    has_draft?: boolean;
    reply_failed?: boolean;
};

export type Delta = {
    op: 'add' | 'remove' | 'patch';
    id: string;
    sort_key?: number;
    patch?: Record<string, unknown>;
};

/** One question for the list, and what the page knew when it asked. */
export type Question = {
    number: number;
    /** View, sort and filters. */
    about: string;
    changes: number;
    list: number;
    pages: number;
};

export const RESORT_BATCH_MS = 5000;

export const useLiveList = defineStore('inbox-live-list', {
    state: () => ({
        viewKey: '' as string,
        rows: {} as Record<string, ListRow>,
        order: [] as string[],
        total: 0,
        nextCursor: null as string | null,
        // TRUE = the server's own order, unfiltered: T-02 deltas describe exactly this list.
        plain: false,
        // The order of a list only the server can order (filters, sorts, queues, saved views).
        serverOrder: null as string[] | null,
        // Counts applied deltas; `changedAt` holds each row's last one, so an answer that is
        // older than a live change is recognised, row by row, and does not undo it.
        changes: 0,
        changedAt: {} as Record<string, number>,
        // The same for each field a live change named. What it never names is this reader's own
        // (unread, draft): only an answer knows that.
        toldAt: {} as Record<string, Record<string, number>>,
        // The age of the row in the answer that gave each row what only an answer knows.
        filledAt: {} as Record<string, string>,
        // The place where the loaded part ends, when there is more after it.
        end: null as number | null,
        // Several questions can be under way at once, and their answers arrive in any order:
        // the last one asked, the newest one answered; the one this list was begun with, what
        // it was about ('' = the list was emptied), and how many pages were added since.
        asked: 0,
        answered: 0,
        begun: 0,
        about: '',
        pages: 0,
        // The age of each row this view has heard of, also of one that left it: the moment the
        // database wrote it, in its own text (UTC), which sorts as the moments do.
        ages: {} as Record<string, string>,
        // Rows whose move, entry or exit waits for the batch: nothing may drop that change.
        waiting: {} as Record<string, boolean>,
        // Waiting rows that are not in the server's newer answer: they go with the batch.
        absent: {} as Record<string, boolean>,
        // The server's answer disagreed about a waiting row: ask again once the batch landed.
        doubted: false,
        askAgainTick: 0,
        // FR-11 batching state
        pendingResort: false,
        pendingChanges: 0,
        resortAffordance: false,
        pointerInside: false,
        entering: {} as Record<string, boolean>,
        leaving: {} as Record<string, boolean>,
        // FR-13 selection (by id — survives resorts by construction)
        selected: [] as string[],
        selectionToken: null as { id: string; count: number; open_windows?: number } | null,
        // FR-31/§13 (step 13): the roving-tabindex listbox's ACTIVE row —
        // J/K and the arrows move it; Enter/O open it; X selects it. It is
        // presentation state, not selection (aria-selected is `selected`).
        activeId: null as string | null,
        // EC-09
        removedViewToast: false,
        _timer: null as ReturnType<typeof setTimeout> | null,
    }),

    getters: {
        orderedRows(state): ListRow[] {
            return state.order
                .map((id) => state.rows[id])
                .filter((row): row is ListRow => row !== undefined);
        },
        // EC-02: selected ids with no row in the current view membership.
        trayIds(state): string[] {
            return state.selected.filter((id) => !state.order.includes(id));
        },
        selectedInView(state): string[] {
            return state.selected.filter((id) => state.order.includes(id));
        },
    },

    actions: {
        ask(about: string): Question {
            return {
                number: ++this.asked,
                about,
                changes: this.changes,
                list: this.begun,
                pages: this.pages,
            };
        },

        /** A newer question has its answer already: this one has nothing more to say. */
        isLate(question: Question): boolean {
            return question.number < this.answered;
        },

        /** Older than what this view already knows of the ticket? Without an age nobody can say. */
        isOlder(id: string, age: unknown): boolean {
            const known = this.ages[id];
            return typeof age === 'string' && known !== undefined && age < known;
        },

        isYounger(id: string, age: unknown): boolean {
            const known = this.ages[id];
            return typeof age === 'string' && known !== undefined && age > known;
        },

        remember(id: string, age: unknown): void {
            if (typeof age === 'string' && !this.isOlder(id, age)) {
                this.ages[id] = age;
            }
        },

        /** It left the view, and this answer is older than that. */
        isGone(row: ListRow, question: Question): boolean {
            const id = row.ticket_id;
            return (
                (this.rows[id] === undefined || id in this.leaving) &&
                ((this.changedAt[id] ?? 0) > question.changes || this.isOlder(id, row.updated_at))
            );
        },

        /**
         * The row of an answer, with what this page knows better: the fields that a live change
         * named after the question left. An answer older than what the question already knew, or than
         * the last one gave, only fills gaps; a younger row is right as it stands.
         */
        newest(row: ListRow, question: Question): ListRow {
            const id = row.ticket_id;
            const mine = this.rows[id];
            const filled = this.filledAt[id] ?? '';
            const age = typeof row.updated_at === 'string' ? row.updated_at : filled;
            if (age > filled) this.filledAt[id] = age;
            if (mine === undefined || this.isYounger(id, age)) {
                return row;
            }
            const heard = (this.changedAt[id] ?? 0) > question.changes;
            if (age < filled || (!heard && this.isOlder(id, age))) {
                return { ...row, ...mine };
            }
            const told = this.toldAt[id] ?? {};
            const better = Object.entries(mine).filter(
                ([field]) => (told[field] ?? 0) > question.changes,
            );
            return { ...row, ...Object.fromEntries(better) };
        },

        hydrate(
            viewKey: string,
            rows: ListRow[],
            total: number,
            nextCursor: string | null,
            plain = false,
            question?: Question,
        ): void {
            // Emptied, no question: every answer still under way is older.
            const from = question ?? this.ask('');
            const { number, about } = from;
            this.answered = this.begun = number;
            this.about = about;
            this.pages = 0;
            if (viewKey === this.viewKey) {
                // A live change younger than this answer: its row stays, or stays away.
                rows = rows
                    .filter((row) => !this.isGone(row, from))
                    .map((row) => this.newest(row, from));
            } else {
                this.ages = {};
                this.filledAt = {};
            }
            for (const row of rows) this.remember(row.ticket_id, row.updated_at);
            this.viewKey = viewKey;
            this.plain = plain;
            this.serverOrder = null;
            this.entering = {};
            this.leaving = {};
            this.changedAt = {};
            this.toldAt = {};
            this.waiting = {};
            this.absent = {};
            this.doubted = false;
            this.endsWith(rows, nextCursor);
            this.rows = Object.fromEntries(rows.map((row) => [row.ticket_id, row]));
            this.order = rows.map((row) => row.ticket_id);
            this.total = total;
            this.nextCursor = nextCursor;
            this.pendingResort = false;
            this.pendingChanges = 0;
            this.resortAffordance = false;
            // Selection is NOT cleared on refetch — FR-13: it survives.
            // The ACTIVE row is presentation state and does NOT survive its
            // row leaving the view: a lit id whose row a refetch dropped is
            // not "lit" in any sense a user can see, and holding it made
            // every ticket action a silent no-op (D1, advisor ruling
            // 2026-08-13 — the dispatcher falls back to the open thread).
            if (this.activeId !== null && !(this.activeId in this.rows)) {
                this.activeId = null;
            }
        },

        /** Its place was in THIS list, and the list still ends there. */
        continues(question: Question, cursor: string): boolean {
            return question.list === this.begun && this.nextCursor === cursor;
        },

        /** The next page says nothing about the rows before it: it is no newer answer to them. */
        appendPage(rows: ListRow[], nextCursor: string | null, question: Question): void {
            this.pages += 1;
            this.endsWith(rows, nextCursor);
            for (const row of rows) {
                const id = row.ticket_id;
                if (this.isGone(row, question)) {
                    continue; // taken out while the page was on its way
                }
                const newest = this.newest(row, question);
                this.remember(id, row.updated_at);
                // It left the loaded part, and here it is again.
                delete this.leaving[id];
                delete this.absent[id];
                if (!(row.ticket_id in this.rows)) {
                    this.order.push(row.ticket_id);
                }
                this.rows[row.ticket_id] = newest;
            }
            this.nextCursor = nextCursor;
        },

        /**
         * A delta from the live feed. `refetch` = it cannot say everything about the row
         * (the reader's own unread count, or a row we never had — T-02's "full-row fetch
         * on cache miss"), so the page asks the server too.
         *
         * A change older than the row is passed over (T-02). Only the way OUT is always taken,
         * however old it is (N-01): the server says whether the ticket came back since.
         */
        applyLive(delta: Delta): 'applied' | 'refetch' {
            const existing = this.rows[delta.id];
            const older = this.isOlder(delta.id, delta.patch?.updated_at);
            if (delta.op === 'remove') {
                this.applyDelta(delta);
                return older ? 'refetch' : 'applied';
            }
            if (older) {
                return 'applied';
            }
            if (existing) {
                const activity = delta.patch?.last_activity_at;
                const news = activity !== undefined && activity !== existing.last_activity_at;
                const beyond = delta.sort_key !== undefined && !this.reaches(delta.sort_key);
                // Back before the batch: what happened to it meanwhile, only the server can say.
                const back = delta.id in this.leaving || delta.id in this.absent;
                // Outside the loaded part it does not come back into it; it is on a later page.
                if (!beyond) delete this.leaving[delta.id];
                this.applyDelta({ ...delta, op: 'patch' });
                return news || beyond || back || existing.unread === undefined
                    ? 'refetch'
                    : 'applied';
            }
            if (typeof delta.patch?.conversation_id !== 'string') {
                return 'refetch'; // not enough to draw a row that opens
            }
            if (this.reaches(delta.sort_key ?? 0)) {
                this.applyDelta({ ...delta, op: 'add' });
            }
            return 'refetch';
        },

        /** Does this position fall inside the part of the list that is loaded? */
        reaches(sortKey: number): boolean {
            if (this.end === null) {
                return true;
            }
            return this.descendingViews().includes(this.viewKey)
                ? sortKey >= this.end
                : sortKey <= this.end;
        },

        endsWith(rows: ListRow[], nextCursor: string | null): void {
            const last = rows[rows.length - 1];
            this.end = nextCursor === null || !last ? null : Number(last.sort_key ?? 0);
        },

        /** T-03: a count is only ever the server's. */
        onServerCount(viewKey: string, count: number): void {
            if (viewKey === this.viewKey && this.plain) {
                this.total = count;
            }
        },

        /**
         * The server's own answer for the loaded part of the list, laid over it without a
         * jump: fields change now, rows enter, leave and move with FR-11's batch.
         *
         * A live change NEWER than this answer wins (the question left before it happened), field
         * by field: what the change did not name comes from the answer.
         * A change that still waits for its batch keeps its place until then, also against a
         * newer answer: the row was promised to the reader, and it moves once, not twice.
         */
        reconcile(
            viewKey: string,
            rows: ListRow[],
            total: number,
            nextCursor: string | null,
            question: Question,
        ): void {
            if (viewKey !== this.viewKey || this.isLate(question)) {
                return;
            }
            this.answered = question.number;
            this.total = total;
            this.nextCursor = nextCursor;
            this.endsWith(rows, nextCursor);
            const ids = rows.map((row) => row.ticket_id);
            const newer = (id: string): boolean => (this.changedAt[id] ?? 0) > question.changes;
            for (const row of rows) {
                const id = row.ticket_id;
                const known = this.rows[id];
                if (this.isGone(row, question)) {
                    continue;
                }
                const newest = this.newest(row, question);
                this.remember(id, row.updated_at);
                delete this.absent[id];
                if (known !== undefined && this.waiting[id]) {
                    this.doubted ||= id in this.leaving || newest.sort_key !== known.sort_key;
                    this.rows[id] = { ...newest, sort_key: known.sort_key };
                    continue;
                }
                if (known === undefined) {
                    this.entering[id] = true;
                }
                delete this.leaving[id];
                this.rows[id] = newest;
            }
            for (const id of Object.keys(this.rows)) {
                if (ids.includes(id)) {
                    continue;
                }
                if (newer(id)) {
                    // It stays for now. At the end of the loaded part a new question decides.
                    const place = Number(this.rows[id]?.sort_key ?? 0);
                    if (place === this.end || !this.reaches(place)) {
                        this.doubted = true;
                        this.queueResort();
                    }
                    continue;
                }
                if (this.waiting[id]) {
                    this.absent[id] = true;
                } else {
                    this.leaving[id] = true;
                }
            }
            this.serverOrder = this.plain ? null : ids;
            const settled = (id: string): boolean => !this.waiting[id] && !newer(id);
            if (ids.filter(settled).join() !== this.order.filter(settled).join()) {
                this.queueResort();
            }
        },

        /** The T-02 consumer. Patches land IN PLACE now; ORDER waits for the batch. */
        applyDelta(delta: Delta): void {
            this.changes += 1;
            this.changedAt[delta.id] = this.changes;
            const told = (this.toldAt[delta.id] ??= {});
            for (const field of Object.keys(delta.patch ?? {})) told[field] = this.changes;
            if (typeof delta.sort_key === 'number') told.sort_key = this.changes;
            delete this.absent[delta.id];
            this.remember(delta.id, delta.patch?.updated_at);
            const existing = this.rows[delta.id];
            if (delta.op === 'patch' && existing) {
                Object.assign(existing, delta.patch ?? {});
                if (typeof delta.sort_key === 'number') {
                    existing.sort_key = delta.sort_key;
                    this.waiting[delta.id] = true;
                    this.queueResort(); // position may have changed — batched
                }
                return;
            }

            if (delta.op === 'add') {
                this.rows[delta.id] = {
                    ...existing,
                    ticket_id: delta.id,
                    conversation_id: String((delta.patch ?? {}).conversation_id ?? ''),
                    sort_key: delta.sort_key,
                    ...(delta.patch ?? {}),
                } as ListRow;
                this.entering[delta.id] = true; // 300 ms highlight at insert
                this.waiting[delta.id] = true;
                this.queueResort();
                return;
            }

            // remove: the row fades + collapses (150 ms), then leaves on the
            // batch; the id stays selected (EC-02 — the tray shows it).
            if (this.rows[delta.id]) {
                this.leaving[delta.id] = true;
                this.waiting[delta.id] = true;
                this.queueResort();
            }
        },

        /** FR-11: the 5 s batcher — sabotage #6 bypasses exactly this. */
        queueResort(): void {
            this.pendingResort = true;
            this.pendingChanges += 1;
            if (this._timer !== null) {
                return;
            }
            this._timer = setTimeout(() => {
                this._timer = null;
                if (this.pointerInside) {
                    // The pointer holds the list still — offer, never yank.
                    this.resortAffordance = true;
                    return;
                }
                this.flushResort();
            }, RESORT_BATCH_MS);
        },

        /** Applies the batched order — the affordance's click lands here too. */
        flushResort(): void {
            if (!this.pendingResort) {
                return;
            }
            for (const id of Object.keys({ ...this.leaving, ...this.absent })) {
                delete this.rows[id];
                delete this.leaving[id];
            }
            const currentIds = Object.keys(this.rows);
            const descending = this.descendingViews().includes(this.viewKey);
            const place = new Map((this.serverOrder ?? []).map((id, index) => [id, index]));
            currentIds.sort((a, b) => {
                if (this.serverOrder !== null) {
                    return (place.get(a) ?? Infinity) < (place.get(b) ?? Infinity) ? -1 : 1;
                }
                const scoreA = Number(this.rows[a]?.sort_key ?? 0);
                const scoreB = Number(this.rows[b]?.sort_key ?? 0);
                if (scoreA !== scoreB) {
                    return descending ? scoreB - scoreA : scoreA - scoreB;
                }
                return a < b === descending ? 1 : -1; // the R-23 lexical tiebreak, in the view's direction
            });
            this.order = currentIds;
            this.waiting = {};
            this.absent = {};
            if (this.doubted) {
                this.doubted = false;
                this.askAgainTick += 1;
            }
            this.pendingResort = false;
            this.pendingChanges = 0;
            this.resortAffordance = false;
            // Same D1 repair as hydrate: a leaving row takes its lit state
            // with it, so the next action targets the open thread instead of
            // silently dereferencing a ghost.
            if (this.activeId !== null && !(this.activeId in this.rows)) {
                this.activeId = null;
            }
            // entering highlights clear on the next frame cycle
            setTimeout(() => {
                this.entering = {};
            }, 350);
        },

        setPointerInside(inside: boolean): void {
            this.pointerInside = inside;
            if (!inside && this.resortAffordance) {
                this.flushResort(); // the pointer left — the held batch lands
            }
        },

        // ── FR-13 selection ────────────────────────────────────────────────
        /** FR-31 J/K (and the mirroring arrows): step the active row. */
        activateStep(delta: 1 | -1): void {
            if (this.order.length === 0) {
                return;
            }
            const index = this.activeId === null ? -1 : this.order.indexOf(this.activeId);
            const next =
                index === -1
                    ? delta === 1
                        ? 0
                        : this.order.length - 1
                    : Math.min(this.order.length - 1, Math.max(0, index + delta));
            this.activeId = this.order[next] ?? null;
        },

        toggleSelect(id: string): void {
            this.selected = this.selected.includes(id)
                ? this.selected.filter((s) => s !== id)
                : [...this.selected, id];
            this.selectionToken = null; // any manual change invalidates a minted token
        },

        rangeSelect(fromId: string, toId: string): void {
            const from = this.order.indexOf(fromId);
            const to = this.order.indexOf(toId);
            if (from === -1 || to === -1) {
                return;
            }
            const slice = this.order.slice(Math.min(from, to), Math.max(from, to) + 1);
            this.selected = [...new Set([...this.selected, ...slice])];
            this.selectionToken = null;
        },

        deselect(id: string): void {
            this.selected = this.selected.filter((s) => s !== id);
            this.selectionToken = null; // the token stands for the whole view, this ticket too
        },

        clearSelection(): void {
            this.selected = [];
            this.selectionToken = null;
        },

        // ── EC-09 ──────────────────────────────────────────────────────────
        onViewRemoved(viewKey: string): void {
            if (viewKey === this.viewKey) {
                this.removedViewToast = true;
            }
        },

        descendingViews(): string[] {
            return ['my_open', 'following', 'rescue', 'mentions'];
        },
    },
});
