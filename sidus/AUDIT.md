# Audit de Sidus by 11:11

Date : 29 novembre 2026. Objet : `sidus/index.html` (prototype, 131 Ko, une seule page).

Méthode : sondes automatiques dans un navigateur (Chromium via Playwright) plus relecture du code. Le script de test du dépôt (`npm run test:sidus`) passe avant et après les corrections.

## Verdict

Le prototype est sain pour une démonstration. Il n'est pas prêt pour de vrais utilisateurs : toute la sécurité vit dans le navigateur, et quatre règles métier laissent passer des abus.

## Ce qui a été mesuré

| Domaine | Résultat |
|---|---|
| Injection de code (XSS) | Aucune faille. Une charge malveillante a été saisie dans 22 champs libres (candidature, fiche film, fiche acteur, recherche) puis affichée sur 20 écrans : rien ne s'exécute. |
| Erreurs JavaScript | Aucune sur l'ensemble des parcours. |
| Accessibilité (WCAG 2 A et AA, axe-core, 11 écrans) | 1 défaut trouvé et corrigé (contraste). 0 après correction. |
| Clavier | 2 défauts trouvés et corrigés (focus des fenêtres). Échap ferme les fenêtres, Espace met en pause. |
| Affichage, 10 largeurs de 320 à 1920 px | 1 défaut trouvé et corrigé (tableaux coupés entre 720 et 768 px). Aucun défilement horizontal. |
| Performance | Accueil : 36 ms par rendu sur ordinateur, environ 280 ms sur un processeur ralenti 4 fois (téléphone moyen). Recherche : 21 ms par touche. |
| Contournement par un utilisateur | Confirmé : en modifiant le stockage du navigateur, un votant devient administrateur et débloque un film verrouillé. |

## Corrigé pendant l'audit

1. **Contraste** : les étiquettes « New », « Top 10 » et « Shortlisted » (blanc sur bleu) étaient à 3,8:1 ; elles sont à 5,7:1.
2. **Fenêtres au clavier** : le focus entre dans la fenêtre à l'ouverture, Tab y reste, et le focus revient au bouton d'origine à la fermeture.
3. **Tableaux sur tablette** : les boutons Viewers, Edit et Pause étaient coupés ; les lignes s'empilent désormais jusqu'à 900 px.
4. **Poids de l'accueil** : 8 344 éléments réduits à 5 410 (moins de points dans les visuels des vignettes), rendu 35 % plus rapide.
5. **Compteur de vues de profil** : il comptait chaque réouverture (présélectionner un acteur ajoutait 2 vues). Il compte une vue par visiteur et par visite.
6. **Enregistrement** : si le navigateur refuse d'enregistrer (stockage plein, par exemple après des photos), un message prévient au lieu d'un échec silencieux.

## À décider (règles métier)

Ces points ne sont pas des bogues : ce sont des choix de produit, non modifiés.

1. **Un film approuvé peut être modifié sans nouvelle validation.** L'agent de vente peut changer le titre, le synopsis, le casting ou le fichier vidéo d'un film en ligne. Cela contourne « on valide avant la mise en ligne ». Recommandation : renvoyer le film en validation quand le fichier vidéo ou le casting change.
2. **Un agent artistique peut s'attribuer un acteur sans son accord.** Il suffit de saisir le nom d'un acteur non représenté. Recommandation : demande de représentation, validée par l'acteur ou par 11:11.
3. **Des fiches d'acteurs sont créées sans leur accord.** Chaque nom saisi dans un casting crée une fiche publique. Pour de vraies personnes, c'est une question de données personnelles (RGPD) : prévoir une fiche minimale, une revendication par l'acteur et un droit de retrait.
4. **La propriété d'un film repose sur le nom de société.** Deux comptes qui saisissent le même nom de société partagent le même Studio. Recommandation : rattacher les films à une organisation validée par 11:11.
5. **Les e-mails de contact des agents sont visibles par tous les rôles**, presse comprise. Recommandation : les réserver aux directeurs de casting et aux agents de vente.

## Limites structurelles (connues)

- **Aucun serveur.** Comptes, droits, validations et statistiques sont dans le navigateur de chacun. Un vrai lancement demande une base de données et une authentification côté serveur : c'est là que les droits doivent être vérifiés.
- **Pas de protection vidéo réelle.** Le marquage du spectateur est un calque visible, retirable avec les outils du navigateur. Il faut un marquage invisible ou un DRM chez un prestataire.
- **Contenus fictifs.** Films, affiches, portraits et lecture sont générés.
- **Interface en anglais uniquement**, pour une plateforme qui vise des talents du monde entier.

## Non couvert

- Aucun test avec un lecteur d'écran réel ni sur un vrai téléphone.
- Aucun test de charge (il n'y a pas de serveur à charger).
- Performance mesurée sur 25 films et 51 acteurs ; au-delà de quelques centaines de titres, l'accueil devra être rendu par morceaux.

---

# Second audit: suggestions

Date: 29 November 2026, on the build with the server gate, film page sections, booking details and Casting lab.

## Measured

| Area | Result |
|---|---|
| Code injection | None. Hostile text in 37 free-text fields (title editor, profile editor, application, search, casting lab) was displayed on 25 screens without running. |
| Accessibility (WCAG 2 A and AA, 12 screens) | No automatic findings. |
| Keyboard | Dialogs take and return focus; Escape and Space work. |
| Layout, 10 widths | One flaw found and fixed: on phones, the section buttons on the film page ran off the screen. They now wrap. |
| Speed | Home renders in 45 ms on a computer, about 310 ms on a simulated mid-range phone. Search costs up to 54 ms per key, twice the earlier figure. |
| Server gate | 30 checks pass: nothing served signed out, setup, request, pending and wrong-password log-ins, admissions, suspension, CSRF, lockout. |
| Tampering | Unchanged: content rules still live in the browser, so a member can unlock a film by editing local storage. The log-in itself cannot be bypassed this way. |

## Suggestions, in order

1. **Move films, profiles and approvals to the server.** Today a sales agent's film or an agent's edit exists only in their own browser, so nobody else sees it. Until this is done, Sidus is a guided demo behind a real door. The same PHP and SQLite on IONOS can hold it.
2. **Add a password reset and email notices.** A member who forgets their password is locked out, and nobody is told when a request is approved. Both need a sending address on the domain (`mail_from` in `config.php`).
3. **Close the two rule gaps from the first audit.** A film edited after approval should go back to 11:11. An agent or publicist should need the actor's or 11:11's agreement before attaching themselves to a profile.
4. **Give casting directors real filters.** Actors can be filtered by region and searched by text. Add language, playing age, availability, where they can work and skills. This is the page they will use most.
5. **Make the home page depend on the role.** Casting directors should land on actors, buyers on market titles, voters on contenders. With 25 titles, the 20 rows repeat each other.
6. **Feed the Casting lab real numbers.** Seven sample films cannot support a prediction. For Europe, the European Audiovisual Observatory's LUMIERE database publishes admissions by film and country. Worldwide grosses need a paid source.
7. **Two-step sign-in for the 11:11 team and sales agents**, who can approve people and add films.
8. **Legal pages before inviting anyone:** terms, privacy notice, the confidentiality text reviewed by a lawyer, and consent wording for actor profiles.
9. **French and Spanish interface.** The platform promotes actors from everywhere and is in English only.
10. **Back up the member database daily.** It is one file in `/sidus-data`.
11. **An insights page for 11:11:** most viewed and shortlisted actors, most watched films, who is active. It is also what agents and sales agents would pay for.
12. **Decide who pays.** Per title for sales agents, per roster for agents, or free while it grows. Several features depend on the answer.

## Not covered

- No test on a real phone or with a real screen reader.
- The Apache rules in `.htaccess` are not exercised by the tests; they must be checked on IONOS after each deployment.
- No penetration test by an outside firm.

---

# Third audit: the live site

Date: 29 November 2026, on https://sidus.1111masterclass.com after the server gate went live. Only the public side was tested: there was no test account for the member side.

## Measured on the live site

| Area | Result |
|---|---|
| What a visitor can reach | Only the front door, Log in and Request access. 11 sensitive addresses (application file, settings, database paths, `.htaccess`, `.git`, backups) returned nothing useful. |
| Lockout | Works: the sixth wrong password in a row is refused for 15 minutes. |
| Forms | A form without its one-time token is refused. Wrong password and unknown email get the same answer. |
| Security headers | All present, including forced HTTPS. The server does not reveal its PHP version. |
| Accessibility (3 pages) | No automatic findings, including best-practice rules. |
| Layout (4 widths, 320 to 1280 px) | No overflow, no undersized controls. |
| Speed | Pages weigh 6 to 8 KB and arrive in about 0.3 s. |
| Third parties | One finding: every page loaded its fonts from Google. |

## Fixed in the code (needs one more upload to IONOS)

1. **Fonts are now served by Sidus itself.** Before, each visit sent the visitor's network address to Google's font service, which European regulators and courts have treated as a personal-data transfer needing consent. No request leaves the site any more; the test fails if one does.
2. **Failed sign-ins and lockouts appear in the activity log**, so the 11:11 team can see an attack in progress.
3. **The session cookie is bound to the exact site** (`__Host-` prefix) on HTTPS.
4. **Unexpected request methods are refused** instead of being answered as a normal page.
5. **The log-in page shows the contact address** for forgotten passwords when `contact` is set in `config.php`.

## Suggestions

1. **Legal notice and privacy policy.** The site has one sentence about data. A French professional site must name its publisher and host, and a site that collects applications needs a privacy policy. This needs your company details.
2. **Password reset.** A member who forgets their password can only write to you. It needs a sending address on the domain.
3. **Two-step sign-in** for the 11:11 admin account, which can approve anyone.
4. **Tell applicants by email** when they are approved or declined (set `mail_from` and `notify`).
5. **Confirm the setup code was emptied** in `config.php` after the admin account was created.
6. **Daily copy of `/sidus-data`.** It is the only place members exist.

## Not covered

- The member side behind the log-in, on the live site.
- The real TLS certificate (this audit ran through a proxy that re-encrypts traffic) and the `http://` to `https://` redirect.
- A penetration test by an outside firm.

---

# Fourth audit: the server step, design and features

Date: 29 November 2026, on the build that keeps films, files, proof and approvals on the server. Method: four automated test suites, an accessibility and layout probe on 12 screens at 6 widths, hostile text in every field of the film form, screenshots at desktop and phone size, and an independent security review of the server code by a second reviewer who had not written it.

## Verdict

The structure is now right for real use: who may do what with a film is decided on the server, and the proof process works end to end. The security review found no way in for outsiders; its three serious findings about members are fixed. Three things still stand between Sidus and real screeners: email is not set up (so applicants' addresses cannot be confirmed and nobody can reset a password), real films need streaming-ready files and real subtitles, and actor profiles still live in the browser.

## Measured

| Area | Result |
|---|---|
| Tests | 4 suites pass: demo (390 and 1280 px), gate, films on the server (local storage and Object Storage, now also covering every security fix), storage signing against Amazon's example. |
| Accessibility (WCAG 2 A and AA, 12 screens) | No automatic findings. Some inline links and text buttons were under 24 px high; fixed. |
| Layout, 6 widths from 320 to 1920 px | No sideways scrolling. The menu wrapped onto two lines at laptop width for casting directors and 11:11 (six entries); fixed. |
| Hostile text in every film field | Nothing ran. Links with quotes or angle brackets, and `javascript:` addresses, are refused. |
| Speed | Each page renders in 4 to 8 ms on a computer; the home page has 675 elements. The application is 215 KB. |
| Films on the server | Proof required by the server, not the page. Members never receive proof documents or invite lists. Files checked by their first bytes. Paused films stop streaming at once. |

## Fixed during this audit

1. **Menu on laptops and tablets.** Six entries no longer push the account button to a second line at 1280 px. Between 760 and 1180 px the menu has a deliberate second row.
2. **Phone home page** a quarter shorter: two films per row on phones.
3. **Six actors on the home page**, so rows are full at two, three and six columns.
4. **Touch targets** of inline links and the Studio's text buttons are at least 24 px.

## Security

An independent reviewer read the server code, ran the site locally and tried to break it as an outsider, a curious member, a dishonest sales agent and a hostile file. **No way in for someone without an account was found.** The serious problems all came from trusting what applicants type about themselves, and from approval not sticking once a film was online. Each finding below was reproduced, then fixed and covered by a test.

| # | Finding | Severity | Now |
|---|---|---|---|
| 1 | Email addresses were never confirmed, yet films can be opened to an address or a whole domain. Anyone could apply in a real casting director's name. | High | When email is set up, applicants get a link to confirm their address, and 11:11 cannot approve until they do. A new request replaces an unconfirmed one. **Until `mail_from` and `site_url` are set on the live site, the admissions page warns that addresses are not checked: check people yourselves before approving.** |
| 2 | A film belonged to everyone whose account showed the same company name, in any letter case, including its contracts. | High | A film belongs to the sales agent who added it. Colleagues cannot share a catalogue until organisations checked by 11:11 exist. |
| 3 | An approved film could be changed completely (screener, cast, audience, proof) and stay online. | High | Changing what 11:11 checked sends the film back to 11:11 and takes it offline until approved again. Festivals, box office and press can still change freely. Proof can never be removed. |
| 4 | An actor account could watch any film whose cast list had the same name. | Medium | Removed. Sales agents invite actors by email. |
| 5 | Play limits, withdrawing a viewer and the confidentiality terms only counted in the browser; anyone allowed to watch could download the screener at will; Object Storage links lasted 6 hours. | Medium | Plays, withdrawal and accepted terms are now kept on the server. A screener opens only through a counted play, at a signed address that lasts the film's length plus an hour. Sales agents see real viewers and can withdraw them. **A member allowed to watch can still record what plays on their screen; only DRM or forensic watermarking stops that.** |
| 6 | Five wrong passwords from anywhere locked any account, including the only admin; parallel attempts slipped past the limit. | Medium | The tight limit is now per address and connection, with a looser limit per address. Attempts are counted before the password is checked. |
| 7 | Every request without a cookie created a session file. | Low | No session for anonymous calls; old sessions are cleaned up. |
| 8 | A sales agent could fill the storage with unsaved uploads, and large pictures could stop the 11:11 film list from loading. | Low | Limits per heading and for unsaved films; Object Storage sizes checked; pictures capped and served at their own address. |
| 9 | Email links used the address the request came from. | Low | Links come only from `site_url`. |
| 10 | Response times showed whether an address was a member. | Low | Same work in both cases; fixed hashing cost. |
| 11 | Applicants could put line breaks and invisible direction marks in names. | Low | Removed on arrival. |
| 12 | Uploaded files were served without a sandbox. | Low | Proof documents download; pictures and video carry a sandbox policy. |
| 13 | PHP errors could show server paths. | Low | Errors are never shown. |
| 14 | Without the setting, data went inside the website. | Low | The default is now outside it. |
| 15 | Members a film was not opened to still learned its file names. | Info | They learn nothing about its files. |

The new test also caught a bug introduced during the work: a save refused for missing proof had already deleted the files left out of it. Nothing is deleted now unless the save is accepted.

**Checked and sound:** every database query uses placeholders; every change needs its one-time token; sessions are private to the site, renewed at sign-in and end at once on suspension; nobody can be made an admin; files are checked by their first bytes and stored under random names; partial downloads behave correctly; the Object Storage secret never leaves the server; no hostile text ran in 30 fields across every screen; scripts run only with the page's one-time code.

## Features to add, in order

1. **Set up email** (`mail_from` and `site_url` in config.php). It turns on address confirmation, which the security review made a priority, and the approval and proof emails already written.
2. **Password reset**, once email works. Approval, ask-for-proof and approval-of-film emails are written but need a sending address (`mail_from`). A member who forgets their password can only write to 11:11.
3. **Streaming-ready screeners.** A raw MP4 only starts quickly if it is saved "for the web" (fast start). Either ask for it in the upload hint and check it, or pass screeners through a video service that makes adaptive streams.
4. **Real subtitles.** The player's subtitles are sample lines. Let sales agents upload `.srt` or `.vtt` files per language.
5. **Organisations.** Films now belong to the sales agent who added them, so two colleagues cannot share a catalogue. Organisations checked by 11:11 would allow that safely.
6. **Actor profiles on the server, with consent.** Profiles, rosters, shortlists, enquiries and interview requests are still in the browser. When they move, an actor (or 11:11) should approve an agent or publicist before they can edit the page.
7. **Two-step sign-in** for 11:11 and sales agents.
8. **Access requests per film on the server**, so a buyer's request reaches the sales agent.
9. **Legal pages:** publisher and host, privacy notice, confidentiality terms reviewed by a lawyer.
10. **French and Spanish interface.**
11. **Daily backup** of `/sidus-data`, and a rule in Object Storage that keeps deleted screeners for a few days.
12. **Notifications inside Sidus:** a small list of what changed since the last visit (film approved, proof requested, interview requested).
13. **DRM or forensic watermarking** for the most sensitive screeners, through a video service. The visible name over the picture deters, but does not stop, recording.

## Design improvements

1. **Real pictures.** Faceless portraits and generated key art make the gallery look unfinished. Before inviting anyone, upload real headshots, posters and stills for a few films; the layout is built around them.
2. **Choose the typeface.** Six options are on the design canvas. The current Didot-style face is the most fashion-like and the thinnest at small sizes.
3. **Shorter picture at the top of the film page.** On a laptop the key art takes 400 px before the title. A wider crop, or the title over the bottom of the picture, would show the title and Watch button without scrolling.
4. **The jump between dark and light.** A casting director moving from Actors to the Casting lab goes from a black page to a white one. Either accept it as "back office", or keep the Casting lab in the member look, since casting directors use it as a creative tool.
5. **Empty states for launch.** With sample content switched off, the home page will be empty until films are approved. Write a short welcome for that moment.

## Not covered

- No test on a real phone, with a real screen reader, or against IONOS Object Storage itself (only a local S3-compatible server).
- The Apache rules in `.htaccess` were read, not run: check them on IONOS after deploying.
- No load test and no outside penetration test.
- The live site was not changed by this audit; the server step and these fixes need one more upload.
