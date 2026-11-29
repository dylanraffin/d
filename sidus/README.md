# Sidus

Private screener platform for the film and TV industry: awards voters, festival programmers, acquisitions buyers and press watch screeners in a streaming-style catalogue, and distributors decide who sees what, for how long.

Single self-contained page: `sidus/index.html` (no build step, no dependencies).

## What the prototype does

**Viewers**
- Streaming-style home: featured billboard, rails for Continue watching, My list, Window closing soon, For your consideration, Festival selections, Market screenings, Series screeners, and titles available by request.
- Title page: logline, credits, award categories, sales territories, festival laurels, and the access rules that apply to you (window end date, plays left, NDA, no download).
- Request access to a title outside your audience, with a note to the distributor.
- Confidentiality agreement before the first play when the distributor requires one.
- Player with a visible watermark (name, company, session ID, UTC time) that moves every 7 seconds, plus a faint tiled email/session pattern. Playback holds when the window loses focus. Resume from where you stopped; starting over uses a play.

**Distributors (Studio)**
- Live screeners, viewers over 30 days, average completion, pending requests.
- Per-title viewers, plays and completion; per-viewer log with withdraw/restore access.
- Approve or decline access requests (approval adds the viewer to the title's invite list).
- Create and edit screeners: audience (all members, by role, or invite list of emails and `@domain.com` entries), window end date, plays per viewer, NDA, generated key art, optional video file.
- Pause a title for everyone.

## Demo accounts

| Account | Role | Sees |
|---|---|---|
| Rosa Lindqvist, Screen Guild | Awards voter | FYC titles, festival films, series |
| Daniel Achterberg, Halcyon Releasing | Acquisitions buyer | Market screenings, invite-by-domain titles |
| Maya Coren, Northlight Pictures | Rights holder | Studio for Northlight's titles |

All titles, companies, people and viewing data are fictional sample content.

## Limits of this prototype

- Data lives in the browser (`localStorage`, uploaded files in IndexedDB). There is no server, no real authentication and no identity verification.
- Without an uploaded file the player draws a generated stand-in for the film.
- The watermark is a visible overlay. It discourages casual leaks; it is not forensic watermarking or DRM.

## Test

```
npm run test:sidus
```

Runs `tools/sidus-smoke.mjs` at 390px and 1280px: sign-in, access request, NDA and watermarked playback with saved progress, studio, approval round trip, new screener, viewer log. Set `SHOTS=/some/dir` to save screenshots.
