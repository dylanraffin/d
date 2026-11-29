# Sidus by 11:11

A streaming platform that promotes actors from everywhere in the world and the international films they're in. It is built for the industry: casting directors, buyers, programmers, voters and press watch; sales agents add films; talent agents and actors keep profiles. The sales agent's rules (who can watch, until when, how many times) work quietly behind the play button.

Single self-contained page: `sidus/index.html` (no build step, no dependencies). Live prototype: https://claude.ai/artifact/EAHSCxk3QFgJkW8hQKNMCo

## Who uses it

| Role | What they do |
|---|---|
| Sales agent | Adds films in the Studio, sets the audience and viewing window, reads who watched. Each cast name they enter creates a talent profile or links to the actor's existing one. |
| Actor | Has a profile: headshot, where they're based, playing age, languages, biography, showreel, film credits. Edits it from "My profile". Can watch the films they're in. |
| Talent agent | Keeps a roster. Adds talents (or claims an unrepresented profile by name), edits their profiles, sees profile views and casting shortlists, answers availability enquiries. Can watch the films their talents are in. |
| Casting director | Watches films, browses the Talent directory, opens profiles from any cast list, plays showreels, shortlists actors and asks the agent about availability. |
| Buyer, programmer, voter, press | Watch what the sales agent has opened to them. |

## Joining and approvals

- **Industry guests apply.** "Apply for access" on the profile screen opens a form: name, work email, company, role, country, professional link, and what brings them to Sidus. The applicant sees "Application under review" until it is decided.
- **The 11:11 team approves.** The 11:11 profile opens an Approvals desk with guest applications to approve or decline. An approved guest gets a profile and can sign in.
- **Films are approved before they go online.** A sales agent submits a title from the Studio; it shows as "In review" and stays invisible to viewers. The 11:11 team previews it, then approves it (online) or declines it (the sales agent can resubmit).

## Talent

- **Talent** tab: every actor on Sidus, filtered by region and searchable by name, country or language. An "Actors from around the world" row sits second on the home page.
- **Actor profile:** headshot, base, playing age, languages, biography, showreel, representation and contact, and the titles they appear in with the role played.
- **From a film:** the cast names on a title page are links, and each title has a Cast section of profile cards.
- **Shortlist and enquiries:** casting directors (and sales agents) shortlist actors; shortlisted talent shows on My list. "Ask about availability" lands in the agent's (or unrepresented actor's) enquiries.
- Headshots are generated silhouettes until someone uploads a photo.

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

25 fictional titles from 25 countries, four of them series, and 51 actor profiles built from their casts. Eight actors have full profiles on the demo agent's roster. All films, companies and people are made up.

| Demo profile | Role | Sees |
|---|---|---|
| Rosa, Screen Guild | Awards voter | Award contenders, festival films, series |
| Daniel, Halcyon Releasing | Acquisitions buyer | Market premieres, invite-by-domain titles |
| Maya, Northlight Pictures | Sales agent | Everything of Northlight's, plus the Studio |
| Leila, Haddad Casting | Casting director | Films, the Talent directory, shortlist, enquiries |
| Oskar, Brenner & Vale Talent | Talent agent | Roster of eight actors, enquiries |
| Noor Brandt | Actor | Her own profile and the film she's in |
| 11:11 Team | Admissions | The Approvals desk: guest applications and films waiting to go online |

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
- The Studio: approving a request, adding a title with a cast, the viewer log.
- Approvals: a guest application, a submitted film staying offline, the 11:11 team approving both, the approved guest signing in and seeing the film.
- Talent: cast names creating and linking profiles, the directory, an actor profile, shortlist, enquiry and showreel as a casting director, the agent's roster and enquiries, an actor editing their own profile.

Set `SHOTS=/some/dir` to save screenshots.
