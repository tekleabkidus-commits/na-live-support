# 0093 — Voice notes in the web chat widget

## Status
Proposed — built on 2027-01-01, not yet confirmed by the owner. Adds no dependency, no table and no permission. The
platform flag `widget.voice_recording` stays off, as Doc 13 FR-16 says; switching it on is the owner's decision.

## Context
Doc 13 FR-16 asks for voice recording behind the platform flag, FR-19 for a switch on each widget. The flag, the menu row
and the kind `voice` existed. Behind the row was a file picker, not a recorder, and the server took what Chrome and Safari record
for a video: both write a sound into a container that can also hold a picture.

## Decision
1. **A recording is a sound when its file names a sound track and no picture track** (`SoundFile`). The server reads that from
   the WebM or MP4 itself; what the page says about the type does not count. Everything else about a file is as before: the
   same intake, the same size limit, the same scan, the same `media` state push.
2. **The recording stays on the device until Send** (the frozen design's own sentence, B3-S06). Discard, Esc, leaving the Messages
   tab and closing the panel close the microphone and drop it. A send that did not get through keeps it.
3. **No time limit of our own.** The documents name a size limit (`media.max_mb`, Doc 04 NFR-05) and no time. The recorder
   asks for 32 kbit/s, which is enough for speech (25 MB is more than an hour), and stops by itself just before the limit; what was
   recorded can still be sent.
4. **The microphone is given to one frame, and only where it is used.** The loader writes `microphone` into the `allow`
   of the panel frame only when voice notes are offered; before, both frames of every widget had it. The panel's document
   answers `Permissions-Policy: microphone=(self)` then, else `microphone=()`, and its `media-src` lets in `blob:` only
   then, because the visitor listens to a recording that exists nowhere else yet. One class answers "are voice notes offered?" for
   the config, the loader and the headers (`VoiceNotes`: platform flag, the widget's switch, file upload).
5. **The widget's switch `behavior.voice` is on by default.** It counts only while the platform flag is on, so nothing
   changes today; and when the platform switches voice on, a widget behaves as the config door already said it would.
6. **The browser's own player**, for the visitor and for staff. It needs two things from us: a door that answers a part of a file
   (`Range`; Safari plays nothing without it), and one jump to the end of a Chrome recording, which does not carry its length.

## Consequences
- A site that sends its own `Permissions-Policy` without our frame keeps the microphone closed. The visitor then reads that this page does
  not let the chat use a microphone (in browsers that tell us; elsewhere the line about the browser's settings).
- The recorder is its own file of 2 KB, loaded with the first press on "Voice note". The bundle gate now checks that it stays so.
