// Code 128 (subset B) encoding for the packing slip's consignment
// barcode. The slip used to draw decorative bars derived from the
// characters themselves - no scanner could read them (owner
// finding, 2026-12-02). This produces a real, scannable code:
// Start B, data, checksum, stop, with quiet zones on both sides.

// Bar/space width patterns for values 0-106 (106 is the stop code).
const PATTERNS = [
    '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
    '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
    '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
    '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
    '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
    '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
    '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
    '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
    '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
    '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
    '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
];

/**
 * The full module sequence for a value: an array of run lengths
 * alternating bar/space, starting and ending with the quiet zones.
 * Returns { runs: number[], total: number } in module units.
 */
export function code128Runs(value) {
    const text = String(value ?? '');
    const data = [];
    for (const ch of text) {
        const c = ch.charCodeAt(0);
        data.push(c >= 32 && c <= 126 ? c - 32 : 31); // '?' for anything outside subset B
    }
    let checksum = 104;
    data.forEach((v, i) => { checksum += (i + 1) * v; });
    const codes = [104, ...data, checksum % 103, 106];

    const runs = [10]; // leading quiet zone (space)
    let isBar = true;
    for (const code of codes) {
        for (const digit of PATTERNS[code]) {
            runs.push(Number(digit));
        }
    }
    runs.push(10); // trailing quiet zone
    return { runs, total: runs.reduce((a, b) => a + b, 0), startsWithBar: false };
}
