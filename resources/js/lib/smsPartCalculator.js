/**
 * Scalenow Bd SMS Part Calculator (exact 1:1 mirror of App\Services\Sms\SmsPartCalculator).
 *
 * - GSM-7: 145 units per part (1-145 = 1, 146-290 = 2, 291-435 = 3).
 * - GSM-7 extended chars (^ { } [ ] ~ | \ €) count as 2 units each.
 * - Any Bangla char, ৳, emoji, or non-GSM-7 char forces UCS-2 Unicode:
 *   1-70 UTF-16 code units = 1 part; >70 = Math.ceil(units / 67).
 */

export const GSM7_PART_SIZE = 145;
export const UNICODE_SINGLE_LIMIT = 70;
export const UNICODE_MULTI_PART_SIZE = 67;

const GSM7_BASIC = "@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";
const GSM7_EXTENDED = "^{}\\[~]|€\f";

export function calculateSmsParts(rawText = '') {
    const text = String(rawText ?? '').replace(/\r\n/g, '\n');
    if (text.length === 0) {
        return {
            encoding: 'gsm7',
            isUnicode: false,
            units: 0,
            chars: 0,
            parts: 0,
            limitPerPart: GSM7_PART_SIZE,
            remaining: GSM7_PART_SIZE,
        };
    }

    let gsmUnits = 0;
    let isGsm = true;
    for (const ch of text) {
        if (GSM7_BASIC.includes(ch)) {
            gsmUnits += 1;
        } else if (GSM7_EXTENDED.includes(ch)) {
            gsmUnits += 2;
        } else {
            isGsm = false;
            break;
        }
    }

    if (isGsm) {
        const parts = Math.ceil(gsmUnits / GSM7_PART_SIZE);
        const capacity = parts * GSM7_PART_SIZE;
        return {
            encoding: 'gsm7',
            isUnicode: false,
            units: gsmUnits,
            chars: gsmUnits,
            parts,
            limitPerPart: GSM7_PART_SIZE,
            remaining: Math.max(0, capacity - gsmUnits),
        };
    }

    // JS string.length is exact UTF-16 code units (emojis outside BMP = 2+ units)
    const unicodeUnits = text.length;
    if (unicodeUnits <= UNICODE_SINGLE_LIMIT) {
        return {
            encoding: 'unicode',
            isUnicode: true,
            units: unicodeUnits,
            chars: unicodeUnits,
            parts: 1,
            limitPerPart: UNICODE_SINGLE_LIMIT,
            remaining: UNICODE_SINGLE_LIMIT - unicodeUnits,
        };
    }

    const parts = Math.ceil(unicodeUnits / UNICODE_MULTI_PART_SIZE);
    const capacity = parts * UNICODE_MULTI_PART_SIZE;
    return {
        encoding: 'unicode',
        isUnicode: true,
        units: unicodeUnits,
        chars: unicodeUnits,
        parts,
        limitPerPart: UNICODE_MULTI_PART_SIZE,
        remaining: Math.max(0, capacity - unicodeUnits),
    };
}
