#!/usr/bin/env python3
"""
Generate the fixed Bangla announcement sounds on the VPS (run once at
deploy, and again only if the wording changes).

    pip3 install gTTS   (already in the bridge requirements)
    apt-get install -y ffmpeg
    python3 generate_sounds.py [/usr/share/asterisk/sounds]

Files land in <sounds>/scalenow/*.wav at 8 kHz mono, with ~0.3s of
leading and ~1.5s of trailing silence - the padding the Phase 0 line
tests proved necessary so the mobile network does not clip the first
or last word.
"""

import os
import subprocess
import sys

SOUNDS = {
    "ac-unmatched": "দুঃখিত, এই নম্বরটি আমাদের সিস্টেমে পাওয়া যায়নি।",
    "ac-busy": "দুঃখিত, এই মুহূর্তে আমাদের এজেন্ট ব্যস্ত আছেন। অনুগ্রহ করে পরে আবার চেষ্টা করুন।",
    "ac-invalid": "দুঃখিত, সঠিক বোতামটি চাপুন।",
    "ac-thanks-confirm": "ধন্যবাদ, আপনার অর্ডারটি নিশ্চিত করা হয়েছে।",
    "ac-thanks-tag": "ধন্যবাদ, আমরা পরে আপনার সাথে যোগাযোগ করব।",
    "ac-default": "আসসালামু আলাইকুম। আপনার অর্ডারটি নিশ্চিত করতে এক চাপুন। অর্ডার না করে থাকলে দুই চাপুন। ধন্যবাদ।",
}


def main():
    root = sys.argv[1] if len(sys.argv) > 1 else "/usr/share/asterisk/sounds"
    out_dir = os.path.join(root, "scalenow")
    os.makedirs(out_dir, exist_ok=True)
    from gtts import gTTS
    for name, text in SOUNDS.items():
        mp3 = f"/tmp/{name}.mp3"
        raw = f"/tmp/{name}.raw.wav"
        dst = os.path.join(out_dir, name + ".wav")
        gTTS(text=text, lang="bn").save(mp3)
        subprocess.run(["ffmpeg", "-y", "-i", mp3, "-ar", "8000", "-ac", "1", raw],
                       check=True, capture_output=True)
        # Pad: 0.3s silence before, 1.5s after (Phase 0 line-test lesson).
        subprocess.run(["ffmpeg", "-y", "-i", raw, "-af",
                        "adelay=300|300,apad=pad_dur=1.5", "-ar", "8000", "-ac", "1", dst],
                       check=True, capture_output=True)
        print("wrote", dst)
    print("done")


if __name__ == "__main__":
    main()
