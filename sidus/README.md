# Sidus by 11:11

A private streaming platform that promotes actors from everywhere in the world and the international films they're in. It is closed to the public: people request access, the 11:11 team approves them, and only then can they log in.

- Live: https://sidus.1111masterclass.com (IONOS web hosting)
- Open demo with sample profiles: https://claude.ai/artifact/EAHSCxk3QFgJkW8hQKNMCo

## Layout of this folder

| Path | What it is |
|---|---|
| `index.html` | The application: one self-contained page. Opened on its own, it runs as an open demo with sample profiles. |
| `server/index.php` | The server gate for IONOS: log in, request access, admissions. The only way to the application on the live site. |
| `site/` | Built output to upload to IONOS. Run `node tools/build-sidus.mjs`. |
| `DEPLOY.md` | How to put `site/` on IONOS. |
| `SECURITY.md`, `AUDIT.md` | Security plan and the audit of 29 November 2026. |

## Who uses it

| Role | What they do |
|---|---|
| 11:11 team | Approves access requests and films, suspends members, edits any profile. |
| Sales agent | Adds films in the Studio with cast, credits, casting director and statement, festivals, press kit, box office and announcement. Sets who can watch and until when. Films go online after 11:11 approval. |
| Actor | Has a profile page and can watch the films they're in. |
| Talent agent | Keeps a roster and edits everything on an actor's page: biography, languages with levels, availability, where they can work, skills, booking contact, showreel link, roles, other credits, up to four headshots. Answers availability enquiries. |
| Publicist / PR | Keeps a client list and manages their headshots and profiles. |
| Casting director | Watches, browses actors and casting directors, shortlists, asks about availability, and uses the Casting lab. Has a profile listing the titles they cast. |
| Buyer, programmer, voter, press | Watch what the sales agent has opened to them. |

## The application

- **Home:** cycling hero, rows of titles, an Actors row, Announcements, Top 10, My list.
- **Film page:** play, Add to my list, announcement, cast with roles, credits, casting supporting statement, festivals, press kit (stills, director's statement, downloadable press notes), box office by territory, More like this.
- **Actor page:** headshots, booking details, showreel, credits on Sidus and elsewhere, festival record, total box office admissions. Booking contacts are shown only to casting directors, sales agents, the 11:11 team and the actor's own side.
- **Casting lab:** pick a genre, a director and up to four actors; see an estimate of cinema admissions and the chance of a festival selection, with the working shown. It is a rough estimate from the released titles on Sidus (sample data), for comparing line-ups, not a forecast.
- **Player:** subtitles, skip intro, resume, a moving mark with the viewer's name, pause when the window goes to the background.
- **Typeface:** Didot for titles, headings and figures (Bodoni Moda where a device has no Didot); a plain sans for small labels and buttons.

## The server gate (live site)

- Signed out, a visitor sees only the front door: Request access and Log in. No film data and no script is sent.
- Passwords are hashed on the server. Forms carry one-time tokens. Five wrong passwords lock an address for 15 minutes.
- Sessions are private to the site, expire after 2 hours idle or 12 hours, and end at once when a member is suspended.
- `/admin` (11:11 only): approve, decline, suspend, remove with deletion of personal details, and an activity log.
- The application is sent only to approved members, with a one-time script nonce.

What the gate does not do yet: films, profiles, lists, approvals of films and viewing figures still live in each member's browser as sample content. Moving them to the server is the next step. See `SECURITY.md`.

## Sample content

25 fictional titles from 25 countries, 51 actors, 16 casting directors. All films, companies, people, festivals and figures are made up.

## Tests

```
npm run test:sidus          # the application as an open demo, at 390px and 1280px
npm run test:sidus:server   # the built site on PHP: gate, admissions, member app, lockout
```
