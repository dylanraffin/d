# Sidus by 11:11

A private screening platform that promotes actors from everywhere in the world and the international films they're in. It is closed to the public: people request access, the 11:11 team approves them, and only then can they log in.

- Live: https://sidus.1111masterclass.com (IONOS web hosting)
- Open demo with sample profiles: https://claude.ai/artifact/EAHSCxk3QFgJkW8hQKNMCo

## Layout of this folder

| Path | What it is |
|---|---|
| `index.html` | The application: one self-contained page. Opened on its own, it runs as an open demo with sample profiles. |
| `server/index.php` | The server gate for IONOS: log in, request access, admissions. The only way to the application on the live site. |
| `server/api.php` | Films, their files and their approval, kept on the server, with every rule checked there. |
| `server/s3.php` | A small client for Object Storage (IONOS or any S3-compatible service), so screeners go straight from the browser to the bucket. |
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
| Publicist / PR | Keeps a client list, manages their headshots and profiles, and receives interview requests from journalists. |
| Journalist or critic | Watches what is opened to the press, sees each actor's press contact and asks the publicist for an interview. |
| Casting director | Watches, browses actors and casting directors, shortlists, asks about availability, and uses the Casting lab. Has a profile listing the titles they cast. |
| Buyer, programmer, voter | Watch what the sales agent has opened to them. |

## The application

- **Two looks.** The member side is a dark gallery: near-black ground, bone text, Didot-style titles, hairline rules, one large image and calm picture grids. No carousels and no hover previews. The back office (Studio, Roster, Admissions, Casting lab, and `/admin` on the server) is light: pale grey ground, white cards with rounded corners, system sans, blue kept for links and small buttons. Film and actor pages keep the member look wherever they are opened.
- **Home:** one featured film, then Films (six, with collection shortcuts), Actors (five, with "Free now"), Industry and Announcements. The menu has four entries: Films, Actors, Industry, My list, plus the member's own desk.
- **Films and Actors:** picture grids with filters. Films: collection, region, genre. Actors: actors or casting directors, free now, region, language.
- **Industry:** Awards season (contenders by category, grouped as Film, Actress, Actor, Directing and craft, and filtered by country; a sales agent names the person as `Best Actress: Name`), Festivals (every selection with section, year and result), Box office (worldwide admissions by territory and by title; gross is added up only within one currency).
- **Adding a film (sales agents):** one form in sections: details, files, credits and casting, press, track record, proof for 11:11, who can watch. Files are dropped or chosen, checked for type and size, listed with a Remove button, and saved only when the form is sent: screener (MP4, MOV or WebM), key art (replaces the generated picture everywhere), up to six stills and a press kit PDF (both shown on the film page).
- **Proof before a film goes online:** the sales agent gives links where the film can be checked and documents showing it exists (certificate of nationality, classification visa, festival letter), at least one rights document (sales agreement, producer's letter), what their rights are, the rights holder, and a signed confirmation. 11:11 sees all of it next to the film, can open each document, and can approve only when the proof is complete. 11:11 can also ask for more proof with a message; the film goes back to the sales agent, who sees the request in their Studio and in the form, adds what is missing and sends it back. Proof documents are visible only to 11:11 and the film's own sales agent.
- **Film page:** play, Add to my list, announcement, cast with roles, credits, casting supporting statement, festivals, press kit (stills, director's statement, downloadable press notes), box office by territory, More like this.
- **Actor page:** headshots, booking details, showreel, credits on Sidus and elsewhere, festival record, total box office admissions. Booking contacts are shown only to casting directors, sales agents, the 11:11 team and the actor's own side.
- **Casting lab:** pick a genre, a director and up to four actors; see an estimate of cinema admissions and the chance of a festival selection, with the working shown. It is a rough estimate from the released titles on Sidus (sample data), for comparing line-ups, not a forecast.
- **Player:** subtitles, skip intro, resume, a moving mark with the viewer's name, pause when the window goes to the background.
- **Typeface:** Inter Tight (medium weight, tight spacing) for titles and figures on the member side, Inter for text. Both cover Vietnamese and Central European letters. The back office uses the system font (San Francisco on Apple devices).

## The server gate (live site)

- Signed out, a visitor sees only the front door: Request access and Log in. No film data and no script is sent.
- Passwords are hashed on the server. Forms carry one-time tokens. Five wrong passwords lock an address for 15 minutes.
- Sessions are private to the site, expire after 2 hours idle or 12 hours, and end at once when a member is suspended.
- **Kinds of account.** On the request page a person picks one of nine kinds, each with one line on what it can do: sales agent, talent agent, publicist, casting director, actor, journalist, buyer, festival programmer, awards voter. The kind decides which space they get after log-in.
- `/admin` (11:11 only): approve, decline, suspend, remove with deletion of personal details, change a member's kind of account (never to admin), members listed kind by kind, and an activity log.
- The application is sent only to approved members, with a one-time script nonce.

## Films on the server (live site)

- Films, their files, their proof and their approval are kept on the server (`api.php`), in the same database as the members.
- Only sales agents add films, and only for their own company. Only 11:11 approves, and only when the proof is complete; the server checks this, not the page.
- Proof documents are sent only to 11:11 and the film's own sales agent. Members are not told they exist.
- Screener, stills and press pack are served only to members the sales agent opened the film to, while it is online and not expired. Screeners stream in ranges; from Object Storage, through signed addresses that expire after six hours.
- Each file is checked by its first bytes: PDFs, JPG, PNG and WebP images, MP4, MOV and WebM videos. Anything else is refused.
- Pausing a film withdraws access at once. Deleting it deletes its files.
- The activity log records each film sent, sent back, approved, declined and deleted, and each request for more proof.

What is still in each member's browser: actor profiles, rosters, lists, shortlists, enquiries, access requests on single films, the Casting lab and viewing figures. Those are the next step. Moving them to the server is the next step. See `SECURITY.md`.

## Formats (HD)

Checked in the browser when a file is chosen, and again on the server for pictures.

| File | Formats | Minimum | Largest |
|---|---|---|---|
| Screener | MP4 in H.264 (plays on every device), MOV or WebM | 1280 × 720 (HD); 1920 × 1080 or more recommended | 200 GB with Object Storage, otherwise the server's upload limit |
| Cover (key art) | JPG, PNG or WebP | 1920 px wide | 50 MB |
| Poster | JPG, PNG or WebP | 1000 × 1500 px | 50 MB |
| Stills (up to 6) | JPG, PNG or WebP | 1920 px on the long side | 40 MB each |

- The original of every picture is kept as uploaded; press download it ("Download the poster (HD)", "Download the cover (HD)", "Download the stills (HD)").
- Pages show a lighter copy: covers and posters at 2560 and 1600 px, made in the browser; stills at 1280 px, made once by the server (PHP's GD extension; without it, the original is shown).
- Screeners are played as uploaded: Sidus does not convert video. The browser reads the resolution before upload and refuses anything below 720p. It warns when a file is 720p rather than 1080p, when the uploader's browser cannot play it (for example ProRes, or H.265 outside Safari), and when an MP4 or MOV is not prepared for streaming ("Fast start" / "Web optimised" off). The server cannot read a video's resolution, so 11:11 should still watch a minute before approving.
- Not accepted: TIFF, PSD, RAW and other picture formats browsers cannot show; MKV and AVI video.

## Sample content

25 fictional titles from 25 countries, 50 actors, 16 casting directors. All films, companies, people, festivals and figures are made up.

## Tests

```
npm run test:sidus          # the application as an open demo, at 390px and 1280px
npm run test:sidus:server   # the built site on PHP: gate, admissions, member app, lockout
npm run test:sidus:films    # films on the server: upload, proof, review, approval, who may open which file
S3_ENDPOINT=http://127.0.0.1:5056 npm run test:sidus:films   # the same, with screeners in a local S3 test server
php tools/sidus-s3-test.php # Object Storage signing against Amazon's published example
```
