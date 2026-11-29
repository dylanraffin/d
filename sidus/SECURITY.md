# Sidus security

## Where it stands today

Sidus is a browser-only prototype. There is no server, so there is nothing that can enforce a rule against a person who wants to break it. The audit confirmed it: by editing the browser's storage, a viewer becomes the 11:11 admin and unlocks a locked film.

That is acceptable for a demo with fictional films. It is not acceptable for real screeners or real people's data. **Do not upload a real film or collect real applications on this version.**

## What the public demo build does protect

`node tools/build-sidus.mjs` writes `sidus/site/`, hardened as far as a static page allows:

- **Content Security Policy.** Only the page's own script may run (pinned by its SHA-256 hash). Nothing can be loaded from, or sent to, another site except the two Google font hosts. Injected scripts and inline event handlers are blocked.
- **No tracking and no third-party code.** No analytics, no external scripts, no cookies.
- **No referrer** is sent when leaving the page.
- **Not indexed** by search engines.
- **`_headers` file** for hosts that read it (Netlify, Cloudflare Pages): HTTPS only (HSTS), no embedding in other sites (clickjacking), no MIME sniffing, camera, microphone, location and screen capture disabled.
- **Escaped output.** The audit injected hostile text into 22 fields across 20 screens; nothing executed.

`SITE=1 npm run test:sidus` runs the full test against the hardened build and fails if the policy blocks anything.

## What "security at the top" requires

A screener platform is trusted with unreleased films. The standard is set by the studios' own audits (the MPA's Trusted Partner Network). The work, in order:

| # | Layer | What it means | How |
|---|---|---|---|
| 1 | Identity | Every person signs in. Two-step sign-in is mandatory. Sessions are tied to a device and expire. | A managed identity service (passkeys or email code plus authenticator), never home-made passwords. |
| 2 | Server-side rules | The server, not the browser, decides who is admitted, who can watch which film, until when and how many times, and who can approve. | A database with per-row access rules, and every action checked on the server. |
| 3 | Video protection | Films are encrypted at rest and in transit, streamed with DRM (Widevine, FairPlay, PlayReady), through links that expire in minutes and work for one session. No downloads. | A video provider with studio-grade DRM. |
| 4 | Forensic watermark | An invisible mark unique to each viewing session, which survives screen recording and a camera pointed at the screen, so a leak is traced to a person. | A watermarking vendor (for example NAGRA NexGuard or Irdeto TraceMark), usually bundled with the video provider. |
| 5 | Audit trail | Every sign-in, play, approval and access change is recorded and cannot be edited. Alerts on unusual activity (many devices, many countries, mass viewing). | Append-only logs and alert rules. |
| 6 | Personal data | Actors and guests are real people. Consent before a profile is public, the right to be removed, data kept in the EU, a privacy notice. | GDPR basics, written into the product. |
| 7 | Operations | Admin accounts use hardware keys. Uploads are scanned. Backups are tested. An outside firm does a penetration test before launch. | Process, plus one paid test. |

The five business-rule gaps in `AUDIT.md` (re-approval of edited films, consent for representation, consent for profiles, company ownership, contact visibility) belong to layers 2 and 6.

## Order of work

1. Layers 1 and 2 first: without them nothing else holds. This turns the prototype into a real multi-user product.
2. Layer 3 and 4 before the first real film is uploaded.
3. Layers 5 to 7 before inviting people outside the team.
