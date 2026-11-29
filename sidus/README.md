# Sidus

A streaming service for international films and series, built for the industry. Awards voters, festival programmers, acquisitions buyers and press open it and press play. The distributor's rules (who can watch, until when, how many times) work quietly behind the play button.

Single self-contained page: `sidus/index.html` (no build step, no dependencies). Live prototype: https://claude.ai/artifact/EAHSCxk3QFgJkW8hQKNMCo

## What viewers get

- **Who's watching?** profile picker.
- **Home:** a full-bleed hero that cycles preview shots of the featured title, then rows of wide thumbnails:
  - Continue watching
  - New on Sidus
  - Top 10 with large numerals
  - Award contenders, Market premieres, Festival favourites
  - Series from around the world
  - Leaving soon
  - one row per genre and one per region
  - My list
  - Available on request
- **Hover card:** on a pointer device, a thumbnail expands into a card with play, add to My list, more info, year, runtime, country and subtitle languages.
- **Films, Series, My list** pages with region and genre filters. Search covers title, original title, country, language, director and distributor.
- **Title page:** play or resume, original title, synopsis, cast, original language, subtitles, awards, an episode list for series, and "More like this".
- **Player:** selectable subtitles, skip intro, 10-second skip, resume where you stopped.

## Screener controls, kept out of the way

- Titles you can't watch stay out of the main rows. They sit in one "Available on request" row, and one click sends the request.
- A single confidentiality agreement on your first confidential title, never asked again.
- Each title page shows one quiet line: available until a date, plays left.
- The player carries a faint moving mark (name, company, session ID, UTC time) and pauses when the window goes to the background.

## Distributors (Studio)

- Live titles, countries of origin, viewers over 30 days, average completion, requests waiting.
- Viewers, plays and completion per title; withdraw or restore access per viewer.
- Approve or decline access requests.
- Add and edit titles: English and original title, country, region, language, subtitles, genre row, audience (all members, by role, or an invite list with `@domain.com` entries), available-until date, plays per viewer, confidential flag, generated artwork and an optional video file.
- Pause a title for everyone.

## Sample content

25 fictional titles from 25 countries, four of them series. All films, companies and people are made up.

| Demo profile | Role | Sees |
|---|---|---|
| Rosa, Screen Guild | Awards voter | Award contenders, festival films, series |
| Daniel, Halcyon Releasing | Acquisitions buyer | Market premieres, invite-by-domain titles |
| Maya, Northlight Pictures | Rights holder | Everything of Northlight's, plus the Studio |

## Limits of this prototype

- Data lives in the browser (`localStorage`, uploaded files in IndexedDB). There is no server, no real sign-in and no identity verification.
- Without an uploaded file, the player draws a generated stand-in with sample subtitle lines. Artwork is generated too.
- The viewer mark is a visible overlay. It discourages casual leaks; it is not forensic watermarking or DRM.
- The layout follows common streaming-app patterns with its own name, colours and artwork.

## Test

```
npm run test:sidus
```

`tools/sidus-smoke.mjs` runs at 390px and 1280px. It covers:

- The profile picker, hero, rows, Top 10 and hover card.
- Films and Series pages with filters.
- A one-click access request.
- The one-time agreement, then playback with the viewer mark, subtitle switching, skip intro and saved progress.
- The Studio: approving a request, adding a title, the viewer log.

Set `SHOTS=/some/dir` to save screenshots.
