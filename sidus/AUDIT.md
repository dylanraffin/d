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
