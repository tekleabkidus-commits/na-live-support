// Doc 04 EC-02 / EC-11, N-03: what staff read about a file that is not here. One text for each state, the same in
// the conversation and in the customer's list of files. `scanning` is a file on hold: for staff it is on its way.
export function fileStateText(texts: Record<string, string>, state: string): string {
    return texts['media_' + (state === 'scanning' ? 'pending' : state)] ?? '';
}
