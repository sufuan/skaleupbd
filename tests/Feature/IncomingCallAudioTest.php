<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Regression guard for "incoming call answers but no audio"
 * (2026-12-16). Three independent causes were fixed together:
 * the audio element was re-registered (and its srcObject reset)
 * on every 500ms timer render, explicit mic constraints gated
 * the track, and the seat endpoint offered opus first against a
 * G.711 trunk leg. These assertions keep all three from
 * regressing silently; real audio still needs a live phone test.
 */
class IncomingCallAudioTest extends TestCase
{
    public function test_phone_audio_path_stays_idempotent_and_g711(): void
    {
        $phone = file_get_contents(resource_path('js/lib/phone.js'));
        $host = file_get_contents(resource_path('js/Components/PhoneHost.jsx'));
        $bridge = file_get_contents(base_path('deploy/pbx/bridge/scalenow_bridge.py'));

        // Remote audio: listeners attach once per session and the
        // same tracks never reset the element.
        $this->assertStringContainsString('attachedSessions', $phone);
        $this->assertStringContainsString('sameTracks', $phone);

        // Stable ref callback: no per-render audio re-registration.
        $this->assertStringContainsString('useCallback((el)', $host);

        // Mic: plain defaults, one grab at a time, live-track reuse.
        $this->assertStringContainsString('getUserMedia({ audio: true })', $phone);
        $this->assertStringNotContainsString('echoCancellation: true', $phone);
        $this->assertStringContainsString('micGrabPromise', $phone);

        // Answer: deduped, audio element unlocked in the gesture.
        $this->assertStringContainsString('answeringSession', $phone);

        // Seat codecs: G.711 only, no opus transcoding in the path.
        $this->assertStringContainsString('allow=ulaw,alaw', $bridge);
        $this->assertStringNotContainsString('allow=opus', $bridge);
    }
}
