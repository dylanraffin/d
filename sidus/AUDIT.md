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
