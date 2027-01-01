// The reply box's side of the ready answers (Doc 07 FR-19, Doc 12 FR-14..FR-16): when "/" opens them,
// where the words land, which placeholders are still open, and which macros in the reply do more than
// write. An insertion fills the box the way typing does; it never sends (B12-S03).
import { computed, nextTick, ref, watch, type Ref } from 'vue';
import { useInboxConnection } from '../stores/inbox/connection';
import { insertAt, placeholdersIn, type InsertedMacro, type MacroCard } from './macros';

export function useMacros(options: {
    conversationId: string;
    t: () => Record<string, string>;
    box: () => HTMLTextAreaElement | null;
    body: Ref<string>;
    mode: Ref<'reply' | 'note'>;
    ready: Ref<boolean>; // the box shows what it should: an empty one is empty
    free: () => Promise<void>; // no letter is being composed
}) {
    const { conversationId, box, body, mode } = options;
    const connection = useInboxConnection();
    const open = ref(false);
    const bySlash = ref(false);
    const early = ref(''); // typed after the slash, before the palette has the keyboard

    /** The palette's own words: the composer's group, without their prefix. */
    const t = computed<Record<string, string>>(() =>
        Object.fromEntries(
            Object.entries(options.t())
                .filter(([key]) => key.startsWith('macro_'))
                .map(([key, value]) => [key.slice('macro_'.length), value]),
        ),
    );

    // ── "/" and the button ─────────────────────────────────────────────────
    // Where the words go, and the text that place belongs to: another text since, and they go to the end.
    let place = { from: 0, to: 0, text: '' };
    function show(slash: boolean): void {
        const el = box();
        const end = body.value.length;
        place = {
            from: el?.selectionStart ?? end,
            to: el?.selectionEnd ?? end,
            text: body.value,
        };
        bySlash.value = slash;
        early.value = '';
        open.value = true;
    }
    function toggle(): void {
        if (open.value) close('');
        else show(false);
    }
    /** An empty line, so that "24/7" and "yes / no" stay what they are. */
    function onEmptyLine(at: number, text: string): boolean {
        const before = text.slice(0, at);
        const after = text.slice(at);
        return (before === '' || before.endsWith('\n')) && (after === '' || after.startsWith('\n'));
    }
    // The LETTER is asked, not the key: an Amharic layout may have the slash on another one.
    function onBeforeInput(event: InputEvent): void {
        const el = box();
        if (open.value && bySlash.value) return tooEarly(event);
        if (event.data !== '/' || event.isComposing || !event.cancelable || el === null) return;
        if (el.selectionStart !== el.selectionEnd || !onEmptyLine(el.selectionStart, el.value)) {
            return;
        }
        event.preventDefault();
        show(true);
    }
    /**
     * The palette is fetched the first time, and a fast agent types on: those letters belong to its search,
     * not to the reply, and an Enter must not reach the box either.
     */
    function tooEarly(event: InputEvent): void {
        if (event.isComposing || !event.cancelable) return;
        if (event.inputType === 'insertText' && event.data !== null) early.value += event.data;
        else if (event.inputType === 'deleteContentBackward') {
            if (early.value === '') close('');
            else early.value = early.value.slice(0, -1);
        } else if (!['insertLineBreak', 'insertParagraph'].includes(event.inputType)) return;
        event.preventDefault();
    }
    /** A keyboard that composes even a slash (some phones): it is in the box, and leaves it again. */
    function onComposed(): void {
        setTimeout(() => {
            const el = box();
            if (el === null || open.value) return;
            const at = el.selectionStart;
            const without = el.value.slice(0, Math.max(0, at - 1)) + el.value.slice(at);
            if (el.value[at - 1] !== '/' || !onEmptyLine(at - 1, without)) return;
            body.value = without;
            void nextTick(() => {
                el.setSelectionRange(at - 1, at - 1);
                show(true);
            });
        }, 0);
    }
    function put(words: string): { start: number; end: number } {
        const same = place.text === body.value;
        const end = body.value.length;
        const done = insertAt(body.value, words, same ? place.from : end, same ? place.to : end);
        body.value = done.text;
        return done;
    }
    function select(start: number, end: number): void {
        void nextTick(() => {
            const el = box();
            el?.focus();
            el?.setSelectionRange(start, end);
        });
    }
    function close(typed: string, elsewhere = false): void {
        open.value = false;
        const caret = typed === '' ? place.from : put(typed).end;
        if (!elsewhere) select(caret, caret);
    }

    // ── the insertion ──────────────────────────────────────────────────────
    const inserted = computed(() => connection.insertedMacros[conversationId] ?? []);
    function keep(macros: InsertedMacro[]): void {
        if (macros.length > 0) connection.insertedMacros[conversationId] = macros;
        else delete connection.insertedMacros[conversationId];
    }
    async function insert(card: MacroCard): Promise<void> {
        open.value = false;
        await options.free();
        const done = put(card.text);
        // With a note no extra step goes (FR-14: "applied on insert-and-send"; a note is not sent).
        if (mode.value === 'reply' && card.actions.length > 0) back([card]);
        const first = placeholdersIn(body.value).find((one) => one.start >= done.start);
        if (first && first.end <= done.end) select(first.start, first.end);
        else select(done.end, done.end);
    }

    // ── placeholders nobody has filled in ──────────────────────────────────
    // A note never reaches a customer and may hold one (Doc 12 BR-04 is about the customer).
    const unfilled = computed(() => (mode.value === 'reply' ? placeholdersIn(body.value) : []));
    function fillNext(): void {
        const at = box()?.selectionEnd ?? 0;
        const next = unfilled.value.find((one) => one.start >= at) ?? unfilled.value[0];
        if (next) select(next.start, next.end);
    }
    /** True: the send is stopped, and the next open placeholder is selected. */
    function stopsSend(): boolean {
        if (unfilled.value.length === 0) return false;
        fillNext();
        return true;
    }

    // ── what goes with the reply ───────────────────────────────────────────
    function back(macros: InsertedMacro[]): void {
        const known = inserted.value.filter((one) => !macros.some((other) => other.id === one.id));
        keep([...known, ...macros.map(({ id, actions }) => ({ id, actions }))]);
    }
    /** Plain copies: they go into the waiting list's store as they are. */
    function going(): InsertedMacro[] {
        return inserted.value.map(({ id, actions }) => ({
            id,
            actions: actions.map((action) => ({ ...action })),
        }));
    }
    function drop(id: string): void {
        keep(inserted.value.filter((one) => one.id !== id));
    }
    function gone(sent: InsertedMacro[]): void {
        keep(inserted.value.filter((one) => !sent.some((other) => other.id === one.id)));
    }
    // An empty reply box holds no macro: a reply begun anew does not carry the steps of the old one.
    watch([mode, body, options.ready], ([now, text, ready]) => {
        if (ready && now === 'reply' && text.trim() === '') keep([]);
    });

    return {
        t,
        open,
        bySlash,
        early,
        toggle,
        close,
        insert,
        onBeforeInput,
        onComposed,
        unfilled,
        fillNext,
        stopsSend,
        back,
        going,
        drop,
        gone,
    };
}
