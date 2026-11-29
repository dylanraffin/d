# Sidus

A private streaming service for international cinema, built for the industry. Awards voters, festival programmers, acquisitions buyers and press watch screeners of films from every region, with original titles, languages and subtitle tracks. Distributors control who sees what, and for how long.

Single self-contained page: `sidus/index.html` (no build step, no dependencies). Live prototype: https://claude.ai/artifact/EAHSCxk3QFgJkW8hQKNMCo

## Viewers

- "Who's screening?" account picker, then a streaming-style home: a billboard that drifts slowly; region chips (Europe, Asia & Pacific, Latin America, Africa & Middle East); rows for Continue watching, a Top 10 among your peer group with large numerals, My list, Window closing soon, International feature submissions, Festival selections, Market screenings, Series from abroad, one row per region, and titles you can request.
- Poster hover actions: play, add to My list, more info.
- Title page: English and original title, country, language, subtitle tracks, award categories, sales territories, festival laurels, an episode list for series, "More like this", and the access rules that apply to you.
- Search by title, original title, country, language, director or distributor.
- Request access to a title outside your audience. Sign a confidentiality agreement before first play when the distributor requires it.
- Player with selectable subtitle tracks (English, French, Spanish, German, Portuguese), shown on the generated stand-in film. A visible watermark (name, company, session ID, UTC time) moves every 7 seconds over a faint tiled email/session pattern. Playback holds when the window loses focus. You can resume where you stopped; starting over uses a play.

## Distributors (Studio)

- Live screeners, countries of origin, viewers over 30 days, average completion, waiting requests.
- Viewers, plays and completion for each title. Withdraw or restore access per viewer.
- Approve or decline access requests.
- Create and edit screeners with English and original title, country, region, original language, subtitle tracks, audience (all members, by role, or an invite list with `@domain.com` entries), window end date, plays per viewer, NDA, generated key art and an optional video file.
- Pause a title for everyone.

## Design

The palette and type follow the ORYZO AI style on Refero (https://styles.refero.design/style/1f204e95-454a-437e-845b-c1b169d35607):

- Warm near-black `#100904` with a bark surface `#382416`.
- Cream ink `#ffedd7`; ember `#dc5000` only for credits.
- 1px dashed cork rules `#40372e`.
- Uppercase weight-500 labels, Inter in place of Halyard Display.
- No shadows.

The streaming layout follows the usual patterns of the genre. All films, companies and people are fictional.

## Demo accounts

| Account | Role | Sees |
|---|---|---|
| Rosa Lindqvist, Screen Guild | Awards voter | Feature submissions, festival films, series |
| Daniel Achterberg, Halcyon Releasing | Acquisitions buyer | Market screenings, invite-by-domain titles |
| Maya Coren, Northlight Pictures | Rights holder | Studio for Northlight's titles |

## Limits of this prototype

- Data lives in the browser (`localStorage`, uploaded files in IndexedDB). There is no server, no real authentication and no identity verification.
- Without an uploaded file, the player draws a generated stand-in with sample subtitle lines.
- The watermark is a visible overlay. It discourages casual leaks; it is not forensic watermarking or DRM.

## Test

```
npm run test:sidus
```

`tools/sidus-smoke.mjs` runs at 390px and 1280px. It covers:

- Sign-in, the Top 10 row and the region filter.
- An access request.
- NDA and watermarked playback, including subtitle switching and saved progress.
- The studio: approving a request, creating a new screener and the viewer log.

Set `SHOTS=/some/dir` to save screenshots.
