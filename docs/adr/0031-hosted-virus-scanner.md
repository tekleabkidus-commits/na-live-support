# ADR 0031 — A hosted virus scanner: attachmentAV, in the EU

**Status:** accepted
**Date:** 2026-12-27
**Owner trigger:** owner ruling 2026-12-27: "a hosted virus scanning service … If the scanner cannot be
reached, files stay on hold, never allowed. Compare two or three providers on price and privacy,
because players send payment screenshots."

## Context

Doc 04 AC-05/EC-11 scans every file. ADR 0008 does it with ClamAV beside the app. On Laravel Cloud,
ClamAV is an add-on of the Enterprise plan only.

## Comparison (prices read on 2026-12-27)

| | attachmentAV | Scanii | Verisys (Ionx) |
|---|---|---|---|
| Price | €49 a month for 50,000 scans | $49 for 1,000, $99 for 5,000, $199 for 10,000 | $39 for 1,000, $79 for 5,000, $199 for 15,000 |
| Place | EU address | EU addresses | EU address |
| The file | deleted right after the scan | deleted when the scan ends | says it is deleted immediately |
| What stays | not stated on the pages we read | results up to 400 days | not stated on the pages we read |
| Certificates | says ISO 27001 and GDPR | — | — |
| Largest file | 10 MB in one call | not compared | not compared |

Sources: [attachmentAV prices](https://attachmentav.com/pricing/virus-malware-scan-api/),
[attachmentAV SDK](https://github.com/widdix/attachmentav-sdk-php),
[Scanii prices](https://scanii.com/pricing),
[Scanii security](https://docs.scanii.com/article/122-security-overview),
[Ionx](https://www.ionxsolutions.com/products/antivirus-api),
[Verisys introduction](https://verisys-av.pages.dev/introduction).

## Decision

1. **attachmentAV, EU address.** Most scans for the money, and the clearest promise about deleting.
2. `MediaScanner` is the interface; `ClamdClient` (Docker) and `HostedScanner` implement it.
   `MEDIA_SCANNER` chooses; an unknown name stops the work.
3. **Only an explicit "clean" passes.** "Infected" rejects. Everything else holds the file: no
   answer, slow, a wrong key, the monthly limit, a redirect, an unknown word, "could not scan".
   A scanner that is away is asked again for 15 minutes (EC-11); one that answers "could not
   scan" is asked three times (NFR-05). Then staff see a marker; the file is never allowed.
4. **Only the bytes leave.** No file name, no customer, no company. The key goes to that host only.
5. **The limit is 10 MB with this scanner** (Docker: `media.max_mb`, 25). A larger file can never be
   scanned, so it is refused at once and the customer is told, instead of waiting for ever.

## Consequences

- Payment screenshots pass through a third company. The owner must sign a data-processing agreement
  (DPA) with it. We did not find or read its DPA.
- We use plain HTTP calls, no new package.
- A file that was put on hold for good is not scanned again later; the customer must send it again.
- The live service was not called: we have no key. `ops:doctor` does it with the harmless test virus.
- Proof: `HostedScannerTest`, `MediaPipelineTest`, `OpsDoctorTest`.
