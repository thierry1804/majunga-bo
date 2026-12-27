# Connexion Google sur l'espace admin

## Intention
Permettre à l'équipe d'entrer dans l'admin avec son compte Google, en plus de l'e-mail et du mot de passe.

## Objectifs et limites
- Seul un utilisateur déjà enregistré, avec la même adresse e-mail, peut se connecter. Aucun compte créé.
- Les rôles et les droits ne changent pas. La connexion par mot de passe reste.
- Hors champ : accès aux données Google (agenda, Drive), liaison ou dissociation de comptes.

## Approches
1. **Bouton officiel Google (retenue)** : le front reçoit un jeton d'identité signé, le back le vérifie.
   Peu de code, aucun secret. Apparence du bouton imposée.
2. Redirection gérée par le serveur : bouton libre, mais secret, adresses de retour et passage du jeton
   à sécuriser. Utile seulement pour accéder aux données Google.

## Fonctionnement
- `POST /api/login/google` reçoit `{ "credential": "<jeton Google>" }`.
- Le back vérifie la signature, l'émetteur, l'expiration, le destinataire (`GOOGLE_CLIENT_ID`) et
  `email_verified`, avec la bibliothèque officielle `google/auth`.
- Utilisateur trouvé : même jeton JWT que la connexion par mot de passe.
- Refus : 401 « Aucun compte n'est associé à cette adresse Google. » ou « Connexion Google refusée. »
- Mêmes limites de tentatives que la connexion par mot de passe.
- Front : le bouton est sous le formulaire, après un séparateur « ou ».
  Sans `VITE_GOOGLE_CLIENT_ID`, il n'est pas affiché. Sans `GOOGLE_CLIENT_ID`, la route répond 503.

## Fermeture de `/api/register`
Route, règle d'accès et entrée de documentation API supprimées. Le front ne l'utilise pas.
Les comptes se créent uniquement depuis l'écran Utilisateurs. Les comptes déjà créés par cette route
ne sont pas supprimés : à vérifier dans la liste des utilisateurs.

## Configuration (à faire par le propriétaire du site)
1. Google Cloud Console : créer un identifiant client OAuth « Application Web », avec les origines
   `https://madabooking.mg` et `http://localhost:5173`.
2. Secret GitHub `VITE_GOOGLE_CLIENT_ID` (dépôt du front), transmis par `deploy.yml`.
3. `GOOGLE_CLIENT_ID` dans le `.env.local` du serveur.

## Vérification
Réponses du back testées avec des jetons valides, expirés, pour un autre destinataire et pour un
e-mail inconnu (clés de test). Essai réel avec Google une fois l'identifiant client créé.

## Laissé à la réalisation
Découpage des classes, texte des messages secondaires, style du séparateur.
