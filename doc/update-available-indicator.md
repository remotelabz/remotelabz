# Alerte de mise à jour (front + workers) et refonte de l'affichage de version

**Date** : 26/12/2026
**Branche front** : `florent-n/issue1425` (créée depuis `dev`, milestone `2.5.0.1`)
**Branche worker** : `florent-n/issue229` (repo `remotelabz/remotelabz-worker`)
**Statut** : **Implémenté le 26/12/2026** (code front + worker écrit)

> **Note de déploiement (à faire manuellement UNE fois sur chaque cible avant la
> première mise à jour déclenchée depuis l'interface)** : les scripts d'update
> sont lancés via `sudo -n`. Ajouter donc la règle sudoers correspondante
> (déjà présente dans les fichiers source du repo, à resynchroniser) :
> - front : `/etc/sudoers.d/remotelabz` doit contenir
>   `REMOTELABZ_UPDATE = /bin/systemctl start remotelabz-update.service, /bin/systemctl start --no-block remotelabz-update.service`
>   (copier `config/sudo/remotelabz` après `visudo -c -f`), et l'unité
>   `bin/systemd/remotelabz-update.service` doit être liée dans
>   `/etc/systemd/system/` avec `systemctl daemon-reload`. Le script tourne dans
>   ce service systemd car Apache applique `ProtectSystem=full` et
>   `ProtectHome=read-only`, ce qui rendrait `/etc` et `/root` en lecture seule
>   dans le processus d'update (sudoers, gitconfig, liens systemd, openvpn…) ;
> - worker : `/etc/sudoers.d/remotelabz-front` doit contenir
>   `REMOTELABZ_UPDATE = /bin/bash /opt/remotelabz-worker/bin/remotelabz-worker-update.sh`
>   (copier `remotelabz-worker/config/sudo/remotelabz-front`).
> Sans cette règle, le bouton Update renvoie une erreur explicite.

## Contexte

Trois problèmes identifiés :

1. **La page `/login` affiche un commit/branch périmé** : le commit affiché est celui du
   fichier `var/git-version.json`, régénéré par le timer systemd `remotelabz-git-version-update.timer`
   (toutes les heures). Après un commit, l'affichage est donc incorrect jusqu'à la prochaine
   exécution du timer. De plus, cet affichage n'est utile qu'en dev et reste incohérent en production.

2. **Aucune alerte de nouvelle version pour l'administrateur** : quand une release (master) ou un
   milestone (dev) avance, l'administrateur n'est pas prévenu qu'un `bin/remotelabz-update.sh`
   est à lancer.

3. **Aucune alerte ni interface pour la mise à jour des workers** : le code worker
   (`remotelabz/remotelabz-worker`, déployé sur `/opt/remotelabz-worker`) se met à jour
   manuellement via `bin/remotelabz-worker-update.sh` sur chaque worker, sans visibilité
   centralisée des versions ni de déclenchement depuis le front.

## Objectifs

1. Remplacer sur la page de login le détail `commit/branch` par une indication de
   **release** (branche `master`) ou de **milestone** (branche `dev`), et par la **branche d'origine**
   pour toute autre branche.
2. Afficher un indicateur **« Update available »** dans le bandeau du haut, à gauche de l'identité,
   **uniquement pour les administrateurs** (`ROLE_ADMINISTRATOR` / `ROLE_SUPER_ADMINISTRATOR`),
   couvrant le **front et les workers**.
3. La vérification de version à distance doit se faire **à la connexion** de l'administrateur, avec
   un **timeout très court** (2 s) pour ne jamais bloquer le login si le réseau est indisponible.
   Le résultat est mis en cache pour éviter d'interroger GitHub/SSH à chaque requête.
4. Créer une **page « Update »** (admin) permettant de lancer la mise à jour du front et de
   chaque worker, avec suivi de l'avancement.

## Rappel de l'existant

| Élément | Emplacement |
|---|---|
| Service de version local (lit `var/git-version.json`) | `src/Service/GitVersionService.php` |
| Script qui génère `var/git-version.json` | `bin/remotelabz-git-version-update.sh` (+ timer systemd) |
| Action `/login` | `src/Controller/SecurityController.php` (méthode `login()`) |
| Page de login | `templates/security/login.html.twig` (lignes 82-90 : bloc commit/branch) |
| Bandeau du haut (identité à droite) | `templates/header.html.twig` (lignes 61-68) |
| Rôles admin | `ROLE_ADMINISTRATOR`, `ROLE_SUPER_ADMINISTRATOR` (héritage dans `config/packages/security.yaml`) |
| Script de mise à jour du front | `bin/remotelabz-update.sh` (git pull, composer, yarn, migrations, restart) |
| Repo GitHub front | `GITHUB_REPOSITORY=https://github.com/remotelabz/remotelabz` dans `.env` |
| Repo GitHub worker | `https://github.com/remotelabz/remotelabz-worker` (dépôt séparé, déployé sur `/opt/remotelabz-worker`) |
| Script de mise à jour du worker | `remotelabz-worker/bin/remotelabz-worker-update.sh` (git pull, bundles, composer, cache:clear, restart de `remotelabz-worker.service` uniquement — les instances en cours ne sont pas touchées) |
| Liste des workers côté front | Entité `ConfigWorker` (`src/Entity/ConfigWorker.php`) : `IPv4`, `queueName`, `available` |
| Accès SSH front → workers | `src/Service/SshService.php` (ssh2), variables `.env` : `SSH_USER_WORKER`, `SSH_USER_PASSWD`, `SSH_WORKER_DIRECTORY=/opt/remotelabz-worker` ; déjà utilisé par `WorkerServiceMonitor` et `Files2WorkerManager` |
| Version worker | Pas de fichier `version` côté worker : la version est le **tag git** de `/opt/remotelabz-worker` (dernière release GitHub worker : `2.5.0`) |
| HTTP client | `symfony/http-client` 6.4 déjà disponible (composer.json) |
| Repo public, pas de token requis | API GitHub (60 req/h non auth) suffisant vu le cache |

## Règles d'affichage de la version (page /login)

Le footer de la page de login affiche `Version {{ version }}` (issue du fichier `version`),
complétée selon la **branche courante** (issue de `var/git-version.json`) :

| Branche courante | Indication affichée | Exemple |
|---|---|---|
| `master` | La dernière **release** GitHub (tag de la release) | `Version 2.5.0 (release 2.5.0)` |
| `dev` | Le **milestone** ouvert courant de dev | `Version 2.5.0-dev (milestone 2.5.0.1)` |
| Autre (ex. `florent-n/issue1425`) | La **branche d'origine** utilisée pour créer la branche | `Version 2.5.0-dev (branche issue de dev, milestone 2.5.0.1)` |

En cas d'échec réseau ou d'erreur GitHub, l'affichage se limite à `Version {{ version }}`
(sans détail), sans erreur visible.

### Détermination de la branche d'origine (cas 3)

Git ne stocke pas la branche source d'une branche fille. On la déduit côté
`GitVersionService` (ou script shell) par :

- `git merge-base <branche> dev` et `git merge-base <branche> master` ;
- on retient la branche dont le **commit de merge-base est le plus récent**
  (`git log -1 --format=%ct <merge-base>`).

Pour `florent-n/issue1425` : merge-base avec `dev` > merge-base avec `master`
→ origine = `dev`. Le résultat est stocké dans `var/git-version.json` (nouvelle clé
`origin_branch`) pour ne pas recalculer à chaque rendu.

### Détermination du milestone en cours (branches dev)

Via l'API GitHub `GET /repos/{owner}/{repo}/milestones?state=open`, on retient le milestone
ouvert **le plus récemment mis à jour** (champ `updated_at`). Pour `dev` actuellement :
`2.5.0.1` (milestone #34).

Alternative envisageable (à trancher) : utiliser le tag le plus récent sur `dev` au lieu du
milestone GitHub. **Décision proposée : milestone GitHub** (cohérent avec le workflow issues).

## Détail technique

### 1. Nouveau service `src/Service/RemoteVersionService.php`

Responsable de l'interrogation de GitHub (avec timeout court et cache) :

- **Méthodes** :
  - `getLatestReleaseVersion(string $repo): ?string` — `GET /repos/{repo}/releases/latest`
    → tag de la release. Utilisé pour le front **et** le worker (repo worker en paramètre).
  - `getCurrentMilestone(): ?string` — `GET /repos/{repo}/milestones?state=open` → titre du
    milestone le plus récent.
  - `getUpdateStatus(): array` — retourne `[
      'front' => ['update_available' => bool, 'current' => string, 'remote' => string],
      'workers' => [
          '<ip>' => ['update_available' => bool, 'current' => string, 'remote' => string, 'reachable' => bool]
      ],
      'update_available' => bool,   // true si front OU au moins un worker
      'checked_at' => DateTime,
      'error' => ?string
    ]`
- **HttpClient Symfony** avec option `timeout => 2.0` (2 secondes) et
  `max_duration => 3.0` pour bloquer toute attente réseau longue.
- **Cache** : résultat mis en cache Symfony (`cache->get('remote_version_check', …)`) avec
  une expiration de **30 minutes** pour limiter les appels API GitHub et ne jamais
  ralentir le login après le premier check. En cas d'échec réseau, le résultat
  `['update_available' => false, 'error' => '…']` est aussi mis en cache (expiration 5 min)
  pour ne pas marteler GitHub en cas de coupure.
- **Logique `update_available` front** (par branche courante) :
  - `master` : `true` si le tag de la release la plus récente n'est pas présent dans
    `git tag` local (ou diffère de la version locale).
  - `dev` / autre branche issue de `dev` : `true` si le milestone courant a été mis à jour
    après le `updated_at` du cache local, **ou** si le HEAD local est en retard sur
    `origin/dev` (vérifiable via `git rev-list --count HEAD..origin/dev > 0` exécuté
    localement, sans réseau).
  - Fallback : si aucune des deux sources n'est disponible → `false` (pas d'alerte fausse).

### 2. Vérification de version des workers

**Même logique que pour le front** (décision validée) : la référence « disponible »
dépend de la **branche courante du worker** (`git -C /opt/remotelabz-worker rev-parse --abbrev-ref HEAD`) :

| Branche du worker | Référence « disponible » | Exemple |
|---|---|---|
| `master` | Dernière **release** GitHub du repo worker | `2.5.0` |
| `dev` | **Milestone** ouvert le plus récent du repo worker | `2.5.0.1` |
| Autre (ex. `florent-n/issue229`) | Branche d'origine (merge-base) + référence de celle-ci | `issue de dev, milestone 2.5.0.1` |

Pour chaque worker `available` de `ConfigWorker` :

- Connexion SSH via `SshService` (mêmes credentials que `WorkerServiceMonitor`),
  **timeout de connexion 2 s** (`stream_context` / `ssh2_connect` avec délai).
- Commandes exécutées sur le worker (une seule connexion, séquence de commandes) :
  - `git -C /opt/remotelabz-worker rev-parse --abbrev-ref HEAD` → branche courante ;
  - `git -C /opt/remotelabz-worker describe --tags --always --dirty` → version courante
    (ex. `2.5.0` ou `2.5.0-3-g6616e9b`) ;
  - `git -C /opt/remotelabz-worker merge-base dev HEAD` / `… master HEAD` +
    `git log -1 --format=%ct` → branche d'origine (cas 3, même algorithme que le front).
- Comparaison avec la référence « disponible » (selon le tableau ci-dessus, via l'API
  GitHub du repo worker) :
  - worker à jour si sa version est **égale ou supérieure** (comparaison semver) ;
  - `update_available = true` sinon.
- Worker injoignable (SSH timeout/échec) : `reachable = false`, **pas d'alerte de version**
  (l'indisponibilité SSH est déjà couverte par `SshConnectionMonitor`), mais signalé
  en gris sur la page Update.
- Le résultat complet (front + workers) est stocké dans le même cache
  `remote_version_check` (30 min). Le check SSH des workers est lancé **en parallèle**
  (threads ou séquence rapide) et **jamais** dans la requête de login : il est déclenché
  par le listener post-login (voir §4) et par la commande console (voir §7).

### 3. Extension de `GitVersionService`

- Ajouter la clé `origin_branch` dans `getFullVersion()` (déduite via les merge-bases,
  calcul local, pas de réseau).
- Le script `bin/remotelabz-git-version-update.sh` ajoute aussi `origin_branch` au JSON
  (calcul shell via `git merge-base` + `git log -1 --format=%ct`).

### 4. `SecurityController::login()`

- **Supprimer** les variables `commit`, `commit_url`, `branch`, `github_url` passées au
  template (plus utilisées).
- **Ajouter** la variable `version_detail` :
  - calculée selon la règle du tableau ci-dessus (appels à `RemoteVersionService`
    uniquement si l'utilisateur a le rôle admin — sinon `null` pour ne pas appeler
    GitHub à chaque login anonyme).
- À la **connexion réussie** (event listener `LoginSuccessEvent`), déclencher le check
  réseau **asynchrone** pour les admins :
  - listener `Security\LoginSuccessEvent` → si l'utilisateur est admin et que le cache
    `remote_version_check` est vide/expiré → lancer le check dans un process forké
    (`exec('… php bin/console remotelabz:check-update --no-interaction &')`) ou via
    le bus de messages Symfony (déjà présent) pour ne **jamais** bloquer la
    redirection post-login.
  - Le check écrit le résultat dans le cache ; le prochain rendu du bandeau le
    consommera.

### 5. `templates/security/login.html.twig`

Remplacer le bloc lignes 82-90 par :

```twig
<p class="footer-text text-left">
    Version {{ version }}
    {% if version_detail %} ( {{ version_detail }} ) {% endif %}
</p>
```

Plus de lien commit/branch. `version_detail` est `null` pour les non-admins (pas d'appel
GitHub), calculée pour les admins (le login page étant publique, on l'affiche quand même
si déjà en cache, sinon `null`).

### 6. `templates/header.html.twig` — indicateur « Update available »

À gauche de `{{ app.user.firstname }}` (ligne 65), insérer pour les admins uniquement :

```twig
{% if is_granted('ROLE_ADMINISTRATOR') and update_status.update_available %}
  <a class="badge text-bg-warning ms-2 text-decoration-none" href="{{ path('admin_update') }}"
     data-bs-toggle="tooltip" data-bs-placement="bottom"
     title="{{ update_status.tooltip }}">
    {{ svg('bell', 's12') }} Update available
  </a>
{% endif %}
```

- `update_status` est injecté via une **extension Twig** (`RemoteVersionExtension`) qui
  lit le cache (pas d'appel réseau au rendu).
- Le tooltip résume : `Front : release 2.5.0 disponible — Workers : 2/3 à jourer`
  (calculé depuis le cache).
- Le badge **liens vers la page Update** (`/admin/update`) : un clic y mène directement
  (remplace l'idée initiale d'un simple tooltip).

### 7. Commande console `remotelabz:check-update`

- `src/Command/CheckUpdateCommand.php` : exécute le check GitHub (front + worker) et
  SSH (workers) et met à jour le cache.
  Utilisée :
  - par le listener post-login (admin),
  - par un timer systemd optionnel (toutes les heures, en parallèle du
    `remotelabz-git-version-update.timer`).

### 8. Page « Update » — `templates/admin/update.html.twig`

**Route** : `#[Route('/admin/update', name: 'admin_update')]` dans un nouveau
`src/Controller/Admin/UpdateController.php`. La restriction `^/admin → ROLE_ADMINISTRATOR`
déjà présente dans `security.yaml` protège la page.

**Contenu de la page** :

| Colonne | Front | Worker 1 (IP) | Worker 2 (IP) | … |
|---|---|---|---|---|
| Version courante | `2.5.0-dev (milestone 2.5.0.1)` | `2.5.0` | `2.4.3` | |
| Version disponible | `release 2.5.0` | `2.5.0` | `2.5.0` | |
| Statut | ✅ à jour / ⚠️ update dispo / ⚪ injoignable | idem | idem | |
| Action | [Update] | [Update] | [Update] | |

- Boutons **désactivés** si le composant est déjà à jour ou injoignable.
- **Ordre imposé : front avant workers** (décision validée). Tant que le front n'est pas
  à jour (ou qu'une update du front est en cours), les boutons Update des workers sont
  **désactivés** avec le libellé « Mettre à jour le front d'abord ». Une fois le front à
  jour, les workers deviennent actionnables (séquentiellement, un par un).
- Confirmation par **modal Bootstrap** uniquement au clic sur le bouton Update d'une
  ligne (« Lancer la mise à jour du worker 10.0.0.5 ? Les instances en cours ne seront
  pas redémarrées. ») — le badge du bandeau ne déclenche rien, il mène à la page.

**Exécution des mises à jour** (longues : composer, yarn, migrations, restart) :

- **Front** : le controller lance `sudo -n /bin/systemctl start --no-block
  remotelabz-update.service` ; l'unité `remotelabz-update.service` exécute
  `bin/remotelabz-update.sh` en root hors du sandbox d'Apache, et le script
  horodate et journalise lui-même sa sortie dans `var/log/update-front.log`
  (préfixe `AAAA-MM-JJ HH:MM:SS` par ligne, aussi en CLI).
- **Worker** : le controller se connecte en SSH au worker et lance
  `nohup /opt/remotelabz-worker/bin/remotelabz-worker-update.sh > /var/log/remotelabz-worker-update.log 2>&1 &`
  (le script worker gère déjà le restart propre de `remotelabz-worker.service` sans
  toucher aux instances en cours).
- **Suivi** : endpoint `GET /admin/update/status` (JSON) qui lit un fichier de statut
  `var/update-status.json` écrit par les processus d'update :
  ```json
  {
    "front":   {"state": "running|done|error", "started_at": "…", "finished_at": "…", "log_tail": "…"},
    "workers": {"10.0.0.5": {"state": "running", "…": "…"}}
  }
  ```
  - écriture du statut : le script d'update (front et worker) est augmenté d'un
    `trap`/wrapper qui met à jour `var/update-status.json` (début, fin, code de retour) ;
  - la page Update **poll** ce endpoint toutes les 5 s (fetch JS) et affiche la
    progression + la fin de log (10 dernières lignes) ;
  - en cas d'erreur, la page affiche le code de retour et un lien vers le log complet.
- **Sécurité** : une seule update à la fois par cible (verrou sur `var/update-status.json`
  via `flock`) ; pas de re-lancement si une update est déjà `running`.

**Fichiers créés / modifiés pour la page Update** :
- `src/Controller/Admin/UpdateController.php` (nouveau)
- `templates/admin/update.html.twig` (nouveau)
- `bin/remotelabz-update.sh` (ajout écriture `var/update-status.json`)
- worker : `remotelabz-worker/bin/remotelabz-worker-update.sh` (ajout écriture
  `var/update-status.json` — **repo worker, à faire dans la branche issue229**)
- `src/Service/UpdateRunner.php` (nouveau : orchestration front/worker, verrou, statut)

### 9. Fichiers créés / modifiés (récapitulatif complet)

**Créés (repo front)**
- `src/Service/RemoteVersionService.php`
- `src/Service/UpdateRunner.php`
- `src/Command/CheckUpdateCommand.php`
- `src/Twig/RemoteVersionExtension.php`
- `src/EventListener/LoginSuccessUpdateCheckListener.php`
- `src/Controller/Admin/UpdateController.php`
- `templates/admin/update.html.twig`
- `doc/update-available-indicator.md` (ce document)

**Modifiés (repo front)**
- `src/Service/GitVersionService.php` — ajout `origin_branch`
- `bin/remotelabz-git-version-update.sh` — écriture de `origin_branch`
- `bin/remotelabz-update.sh` — écriture du statut `var/update-status.json`
- `src/Controller/SecurityController.php` — suppression `commit/branch`, ajout `version_detail`
- `templates/security/login.html.twig` — nouveau bloc footer version
- `templates/header.html.twig` — badge « Update available »
- `config/services.yaml` — enregistrement des nouveaux services, params
  `github_repository`, `github_worker_repository`
- `.env` — nouvelle variable `GITHUB_WORKER_REPOSITORY` (défaut
  `https://github.com/remotelabz/remotelabz-worker`)
- `var/git-version.json` — nouvelle clé `origin_branch` (régénérée par le timer)

**Modifiés (repo worker — branche `florent-n/issue229`)**
- `bin/remotelabz-worker-update.sh` — écriture du statut
  `var/update-status.json` (même format que le front)

## Périmètre hors du scope (phase 2, à discuter)

- Notification par e-mail / message de site en cas de nouvelle version.
- Vérification automatique périodique (timer) pour les non-admins.
- Affichage de la version sur les pages worker.
- Mise à jour automatique (sans validation admin) via timer.
- Gestion des bundles partagés (`network-bundle`, `remotelabz-message-bundle`) : les
  deux scripts d'update pinnent déjà les versions (1.0.4 / 1.0.10) — à centraliser plus tard.

## Décisions validées (26/12/2026)

1. **Milestone GitHub** pour `dev` (milestone ouvert le plus récemment mis à jour) — validé.
2. **Déclenchement du check uniquement pour les admins** — les users ne doivent pas être
   informés. Aucun check ni affichage pour les non-admins (pas d'appel GitHub/SSH,
   pas de badge, pas de détail de version).
3. **Timeout réseau 2 s** — validé.
4. **Page Update dédiée** `/admin/update` (pas de modal général). Le modal n'apparaît
   **qu'au clic sur le bouton Update** d'une ligne, pour valider le déclenchement de
   cette mise à jour spécifique. Le badge du bandeau mène à la page sans action.
5. **Ordre de mise à jour : front d'abord, puis workers** — les boutons workers sont
   désactivés tant que le front n'est pas à jour (voir §8).
6. **Version « disponible » des workers : même logique que le front** (release GitHub
   sur `master`, milestone GitHub sur `dev`, branche d'origine + référence de celle-ci
   pour les autres branches) — validé. Le repo worker possède bien des milestones
   GitHub ouverts (`2.5.0.1`, `2.5.1`).

## Tests

- Unit : `RemoteVersionService` (mock HttpClient, branches master/dev/autre, timeout,
  version worker avec les 3 cas de branche).
- Unit : détection `origin_branch` (repo test avec 3 branches).
- Unit : `UpdateRunner` (verrou, écriture du statut, SSH mocké).
- Manuel :
  - login admin sur `dev` → footer affiche `milestone 2.5.0.1`, badge visible si
    `origin/dev` a avancé ou si un worker est en retard.
  - login admin sur `florent-n/issue1425` → footer affiche `branche issue de dev,
    milestone 2.5.0.1`.
  - couper le réseau → login ne ralentit pas, footer sans détail, pas de badge.
  - login non-admin → aucun appel GitHub/SSH, footer sans détail, pas de badge.
  - page Update : front en retard → boutons workers désactivés (« Mettre à jour le
    front d'abord ») ; après update du front → boutons workers réactivés.
  - page Update : worker en retard → bouton actif, modal de confirmation au clic,
    lancement SSH, polling du statut, log de fin affiché.
  - page Update : double clic sur Update → second lancement refusé (verrou).
  - worker sur `dev` → référence = milestone worker le plus récent ; worker sur
    `master` → référence = release worker ; worker sur branche issue → origine déduite.
  - worker injoignable → ligne grise « injoignable », pas de badge de version.
  - update worker réelle : les instances en cours ne sont pas redémarrées,
    `remotelabz-worker.service` relancé proprement.
