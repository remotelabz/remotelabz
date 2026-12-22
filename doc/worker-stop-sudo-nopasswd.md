# Arrêt du service Worker via la console admin : `sudo: a terminal is required to read the password`

> Erreur observée le 22/12/2026 sur `192.168.11.131` (front) → worker `192.168.11.132` :
>
> ```
> app.ERROR: Failed to stop service via ssh: Remote command failed with exit code 1:
> sudo: a terminal is required to read the password; either use ssh's -t option or configure an askpass helper
> sudo: a password is required
> __REMOTELABZ_EXIT_CODE__:1
> {"url":"/admin/service/stop?service=remotelabz-worker&ip=192.168.11.132", ...}
> ```

- **Front** : dépôt `remotelabz` (`/home/florent/remotelabz`)
- **Worker** : dépôt `remotelabz-worker` (`/home/florent/remotelabz-worker`), installé dans `/opt/remotelabz-worker`

---

## 1. Comment fonctionne l'arrêt d'un worker

| # | Étape | Code |
|---|-------|------|
| 1 | Le bouton **Stop** de la page `/admin/services` fait un `GET /admin/service/stop?service=remotelabz-worker&ip=<ip>` | `templates/service/index.html.twig:202` |
| 2 | `ServiceController::stopServiceAction()` instancie `WorkerServiceMonitor` avec les identifiants SSH du `.env` du front (`SSH_USER_WORKER`, `SSH_USER_PASSWD`, `SSH_USER_PUBLICKEY_FILE`, `SSH_USER_PRIVATEKEY_FILE`) | `src/Controller/ServiceController.php:338-406` |
| 3 | `WorkerServiceMonitor::stop()` ouvre une connexion `ssh2_connect()` + auth (pubkey, repli mot de passe), puis exécute **`sudo systemctl stop remotelabz-worker`** via `ssh2_exec()` | `src/Service/Monitor/WorkerServiceMonitor.php:102-136, 222-250` |
| 4 | `ssh2_exec()` exécute la commande **sans allouer de pseudo-terminal (PTY)** — il n'y a donc **aucun terminal** au sens de sudo | — |
| 5 | Sur le worker, `sudo` cherche une règle **NOPASSWD** correspondant à l'utilisateur SSH + la commande. S'il n'en trouve pas, il demande un mot de passe → sans TTY, c'est **impossible** → exit code 1, message « a terminal is required to read the password » | `/etc/sudoers.d/remotelabz-worker` côté worker |

**Points clés pour le diagnostic :**

- La connexion SSH et l'authentification **ont réussi** (la commande a bien été lancée : le marqueur `__REMOTELABZ_EXIT_CODE__:1` est présent, ajouté par `executeRemoteCommand()`). Le problème est **100 % côté sudoers du worker**, pas côté SSH du front.
- Ce comportement est *conçu ainsi* : tout appel `sudo` via `ssh2_exec()` **doit** être couvert par une règle `NOPASSWD` sur le worker. On ne « corrige » pas ça côté front (pas de PTY, pas de saisie de mot de passe possible dans la console web).

---

## 2. Analyse des causes

### 2.1 Cause directe

Sur `192.168.11.132`, `sudo` ne trouve **pas de règle NOPASSWD applicable** pour :

- utilisateur : `remotelabz-worker` (valeur de `SSH_USER_WORKER` dans le `.env` du front)
- commande : `/usr/bin/systemctl stop remotelabz-worker`

→ sudo tente de demander un mot de passe → pas de TTY (ssh2_exec) → échec immédiat.

### 2.2 Pourquoi la règle NOPASSWD n'est pas appliquée

Le fichier sudoers du worker (`config/sudo/remotelabz-worker` du dépôt worker, copié dans `/etc/sudoers.d/remotelabz-worker` par `bin/install.sh:1015-1017`) contient aujourd'hui des **expressions régulières** :

```sudoers
Cmnd_Alias REMOTELABZ_STOP = /usr/bin/systemctl ^stop remotelabz-[a-zA-Z0-9_-]+.(service|slice|timer)?$
...
%remotelabz-worker  ALL = (ALL) NOPASSWD: REMOTELABZ_START, REMOTELABZ_STOP, ...
%www-data           ALL = (ALL) NOPASSWD: ...
```

Scénarios possibles, **par ordre de probabilité** :

#### Scénario A — Le sudo actif sur le worker est `sudo-rs` (le plus probable sur Ubuntu 25.10 / 26.04)

- Depuis **Ubuntu 25.10** (et sur **26.04 LTS**), le binaire `sudo` par défaut est **sudo-rs** (réécriture en Rust). L'implémentation historique (GNU sudo, projet sudo.ws) est toujours fournie dans le paquet `sudo`, avec des binaires suffixés `.ws` (`/usr/bin/sudo.ws`, `/usr/bin/visudo.ws`).
- **sudo-rs ne prend pas en charge les expressions régulières dans sudoers** (confirmé par la FAQ officielle de sudo-rs : « matching commands using regular expressions » est listé comme non supporté). Les lignes `^...$` du fichier sont rejetées → les règles NOPASSWD ne s'appliquent plus → mot de passe requis.
- Le script d'installation du worker gère ce cas (commit `3abab58` « Update install for ubuntu 26 », `bin/install.sh:965-968`) en basculant l'alternative :
  ```bash
  # Install old sudo to allow regex in sudoers
  update-alternatives --list sudo
  update-alternatives --set sudo /usr/bin/sudo.ws
  ```
  **Mais ce basculement n'est fait qu'à l'installation**, et seulement si le paquet `sudo` (GNU) est présent (le script ne l'installe jamais explicitement). Conséquences :
  - un worker installé **avant** ce commit → sudo-rs actif → tous les `sudo` du front échouent ;
  - un worker **upgradé 24.04 → 26.04** → sudo-rs devient actif (l'upgrade ne rebascule pas l'alternative) → idem. C'est le cas classique documenté par Canonical ;
  - `bin/remotelabz-worker-update.sh` (mise à jour du code) **ne recopie ni le fichier sudoers, ni l'alternative** → les workers existants ne sont jamais rattrapés.
- ⚠️ **Effet collatéral** : si le worker tourne sous sudo-rs, **toutes** les règles du fichier qui comportent des motifs dans les arguments (`chown root\:remotelabz-worker /var/lib/lxc/*`, `tar xzf /var/lib/lxc/*`, …) sont aussi rejetées → la gestion LXC/LVM/réseau du worker est potentiellement cassée aussi, pas seulement le stop du service. À vérifier au diagnostic.

#### Scénario B — Le fichier `/etc/sudoers.d/remotelabz-worker` est absent ou obsolète

Installation manuelle, script partielle, suppression accidentelle, ou version très ancienne du fichier. → Aucune règle NOPASSWD pour systemctl.

#### Scénario C — L'utilisateur SSH n'est pas dans le groupe

Les règles sont écrites sur le **groupe** `%remotelabz-worker` (et `%www-data`), pas sur l'utilisateur. Si sur ce worker `remotelabz-worker` n'est pas membre du groupe `remotelabz-worker` (installation ancienne sans la ligne `usermod -aG remotelabz-worker remotelabz-worker`, `bin/install.sh:983`), aucune règle ne s'applique.

#### Scénario D — Erreur de syntaxe du fichier côté worker

Un fichier sudoers.d qui ne parse pas est ignoré (en partie ou en totalité). À vérifier avec `visudo -c`.

**À noter** : avec GNU sudo ≥ 1.9.9, la regex actuelle `^stop remotelabz-[a-zA-Z0-9_-]+.(service|slice|timer)?$` **matche bien** « stop remotelabz-worker » (backtrack sur `.`), et les anciennes versions du fichier (globs `systemctl stop remotelabz*`) matchaient aussi. Donc « GNU sudo + fichier présent + groupe correct » = fonctionnement. Le scénario A est celui qui explique le mieux l'échec.

### 2.3 Défauts potentiels identifiés dans le code

**Worker (`remotelabz-worker`)**

| # | Lieu | Défaut |
|---|------|--------|
| W1 | `bin/install.sh:965-968` | Le basculement vers `/usr/bin/sudo.ws` **n'installe pas** le paquet `sudo` (GNU) en prérequis et n'est **pas vérifié** (le `success "Old sudo package installed ✔️"` s'affiche quoi qu'il arrive ; avec `set -e` en tête de script, un échec *interrompt l'installation complète* au lieu de signaler un prérequis manquant) |
| W2 | `bin/install.sh:1015-1017` | Copie du sudoers **sans** `visudo -cf` préalable, **sans** backup de l'ancien fichier |
| W3 | `bin/remotelabz-worker-update.sh` | La mise à jour du code **ne recopie jamais** le fichier sudoers ni ne revérifie l'alternative → pas de chemin de migration pour les workers existants |
| W4 | `config/sudo/remotelabz-worker` | Dépendance aux regex (GNU sudo ≥ 1.9.9 uniquement) pour des commandes système simples qui pourraient être listées explicitement |

**Front (`remotelabz`)**

| # | Lieu | Défaut |
|---|------|--------|
| F1 | `WorkerServiceMonitor.php:70,123` | `sudo` sans `-n` : l'échec produit un message cryptique (« a terminal is required… ») au lieu du direct « sudo: a password is required » |
| F2 | `WorkerServiceMonitor::stop()/start()` + `ServiceController` | Retour booléen uniquement : la console admin n'affiche que « Service remotelabz-worker doesn't stopped successfully », **la vraie cause ne sort que dans `var/log`** — c'est ce qui a allongé le diagnostic |
| F3 | `SshConnectionMonitor` (`ssh-connection-check`) | Vérifie l'auth SSH mais **pas la capacité sudo** : le problème est invisible avant de cliquer sur Stop |

---

## 3. Diagnostic sur le worker fautif (192.168.11.132)

À exécuter **en root** (garder une **seconde session SSH ouverte** avant de toucher à sudo) :

```bash
# 1. Quelle implémentation sudo est active ?
sudo --version
readlink -f "$(command -v sudo)"
update-alternatives --display sudo
dpkg -l 'sudo*'          # paquet sudo (GNU) et/ou sudo-rs installés ?

# 2. Le fichier sudoers est-il présent et à jour ?
ls -l /etc/sudoers.d/
cat /etc/sudoers.d/remotelabz-worker
visudo -c                # avec l'implémentation active
# si sudo-rs actif : visudo.ws -c /etc/sudoers.d/remotelabz-worker  (si GNU sudo installé)

# 3. L'utilisateur est-il dans le groupe ?
id remotelabz-worker

# 4. Que voit l'utilisateur en pratique ?
sudo -u remotelabz-worker sudo -n -l 2>&1 | head -30
sudo -u remotelabz-worker sudo -n systemctl status remotelabz-worker 2>&1 | head -5

# 5. Le worker tourne-t-il sous un Ubuntu récent ?
. /etc/os-release && echo "$VERSION_CODENAME ($VERSION_ID)"
```

**Interprétation :**

| Résultat | Conclusion |
|----------|-----------|
| `readlink` → `/usr/bin/sudo-rs` (ou `sudo --version` → sudo-rs) | **Scénario A** : basculer l'alternative (phase 1, option A) ou assainir le sudoers (option B) |
| Fichier absent / contenu différent du dépôt | **Scénario B** : recopier le fichier du dépôt (phase 1) |
| `id remotelabz-worker` sans `remotelabz-worker` dans les groupes | **Scénario C** : `usermod -aG remotelabz-worker remotelabz-worker` puis reconnexion |
| `visudo -c` en erreur | **Scénario D** : corriger/retirer le fichier (backup avant !) |
| `sudo -n systemctl status remotelabz-worker` → rc 0/3/4 | sudo est sain : le stop devrait marcher, revérifier le `.env` du front (user, clés) |

Vérifications complémentaires sur le **front** (`192.168.11.131`) :

```bash
grep -E 'SSH_USER_WORKER|SSH_USER_PASSWD|SSH_USER_PRIVATEKEY_FILE|SSH_USER_PUBLICKEY_FILE' /opt/remotelabz/.env
# les clés du front doivent être dans /home/remotelabz-worker/.ssh/authorized_keys du worker
```

---

## 4. Plan d'action

### Phase 1 — Débloquer 192.168.11.132 immédiatement (sans code)

> Toujours avec une seconde session SSH ouverte.

**Option A (rapide) — remettre GNU sudo en place** (c'est l'intention existante du script d'install) :

```bash
apt-get install -y sudo                      # le paquet GNU (fournit /usr/bin/sudo.ws)
update-alternatives --set sudo /usr/bin/sudo.ws
readlink -f "$(command -v sudo)"             # doit répondre /usr/bin/sudo.ws
cp /etc/sudoers.d/remotelabz-worker{,.bak.$(date +%F)} 2>/dev/null || true
# recopier la version du dépôt si le fichier local est obsolète :
cd /opt/remotelabz-worker && cp config/sudo/remotelabz-worker /etc/sudoers.d/ && chmod 440 /etc/sudoers.d/remotelabz-worker
visudo -c
usermod -aG remotelabz-worker remotelabz-worker
sudo -u remotelabz-worker sudo -n systemctl status remotelabz-worker | head -3   # doit fonctionner
```

**Option B (recommandée, plus propre) — rendre le sudoers compatible avec les deux implémentations** : appliquer le fichier `config/sudo/remotelabz-worker` de la phase 2 (liste explicite, sans regex/glob) sur le worker, puis l'option A n'est plus nécessaire pour le start/stop du front (les règles runtime LXC/LVM restent quant à elles GNU-only, cf. phase 2).

Puis **tester depuis la console admin** : Stop → Start du worker 192.168.11.132.

### Phase 2 — Corrections côté worker (`remotelabz-worker`)

#### 2.1 Nouveau `config/sudo/remotelabz-worker` — liste explicite, compatible sudo-rs **et** GNU sudo

Principe : pour les commandes `systemctl` du front, on **liste les unités explicitement** (pas de regex, pas de glob). Les règles runtime (LXC, LVM, réseau, rsync) restent en globs — elles nécessitent GNU sudo, d'où le maintien de l'alternative `sudo.ws` (cf. 2.2).

> Option plus défensive : scinder en deux fichiers `/etc/sudoers.d/remotelabz-front` (liste explicite, parsé par n'importe quelle implémentation) et `/etc/sudoers.d/remotelabz-runtime` (globs GNU-only), pour que l'échec de parse d'un des deux n'enterre pas l'autre.

Contenu proposé (à adapter à la liste d'unités réelle — `ls /etc/systemd/system/remotelabz-*` sur un worker de référence) :

```sudoers
# Sudoers RemoteLabz worker — compatible sudo-rs et GNU sudo
# (pas de regex ni de glob dans les arguments des alias REMOTELABZ_*)

Cmnd_Alias REMOTELABZ_START   = /usr/bin/systemctl start remotelabz-worker, /usr/bin/systemctl start remotelabz-worker.service, /usr/bin/systemctl start remotelabz-cache, /usr/bin/systemctl start remotelabz-cache.service
Cmnd_Alias REMOTELABZ_STOP    = /usr/bin/systemctl stop remotelabz-worker, /usr/bin/systemctl stop remotelabz-worker.service, /usr/bin/systemctl stop remotelabz-cache, /usr/bin/systemctl stop remotelabz-cache.service
Cmnd_Alias REMOTELABZ_RESTART = /usr/bin/systemctl restart remotelabz-worker, /usr/bin/systemctl restart remotelabz-worker.service, /usr/bin/systemctl restart remotelabz-cache, /usr/bin/systemctl restart remotelabz-cache.service
Cmnd_Alias REMOTELABZ_STATUS  = /usr/bin/systemctl status remotelabz-worker, /usr/bin/systemctl status remotelabz-worker.service, /usr/bin/systemctl status remotelabz-cache, /usr/bin/systemctl status remotelabz-cache.service, /usr/bin/systemctl is-active remotelabz-worker, /usr/bin/systemctl is-active remotelabz-worker.service, /usr/bin/systemctl is-active remotelabz-cache, /usr/bin/systemctl is-active remotelabz-cache.service

# Runtime worker (globs : GNU sudo uniquement)
Cmnd_Alias LVM_CMD  = /usr/sbin/vgs, /usr/sbin/lvs, /usr/sbin/vgdisplay, /usr/sbin/vgcreate, /usr/sbin/pvcreate, /usr/sbin/lvcreate, /usr/sbin/lvremove
Cmnd_Alias LXC_CMD  = /usr/bin/lxc-create, /usr/bin/lxc-ls, /usr/bin/lxc-destroy, /usr/bin/chown root\:remotelabz-worker /var/lib/lxc/*, /usr/bin/tar xzf /var/lib/lxc/*
Cmnd_Alias COPY_CMD = /usr/bin/rsync

%remotelabz-worker ALL = (ALL) NOPASSWD: REMOTELABZ_START, REMOTELABZ_STOP, REMOTELABZ_RESTART, REMOTELABZ_STATUS, LVM_CMD, LXC_CMD, /usr/sbin/ip, /usr/sbin/iptables, /usr/bin/ovs-vsctl, /usr/bin/systemd-run, /usr/bin/lsof, /usr/bin/ps x, /usr/sbin/findmnt, /usr/bin/mount, /usr/bin/umount
%www-data          ALL = (ALL) NOPASSWD: /usr/sbin/ip, /usr/sbin/iptables, /usr/bin/ovs-vsctl, REMOTELABZ_START, REMOTELABZ_STOP, REMOTELABZ_RESTART, REMOTELABZ_STATUS, LVM_CMD, LXC_CMD, /usr/bin/systemd-run, COPY_CMD
```

À valider par `visudo -cf` **et** `sudo -u remotelabz-worker sudo -n systemctl status remotelabz-worker` avant déploiement.

#### 2.2 `bin/install.sh` — rendre la bascule sudo robuste

- **Installer explicitement** le paquet GNU : `apt-get install -y sudo` avant la bascule d'alternative ;
- **Vérifier** après bascule : `readlink -f "$(command -v sudo)"` doit être `/usr/bin/sudo.ws` (sinon `die` avec un message clair) ;
- **Valider** le sudoers avant activation : `visudo -cf config/sudo/remotelabz-worker`, backup de l'ancien (`cp -a /etc/sudoers.d/remotelabz-worker{,.bak.$(date +%s)}`), puis copie + `chmod 440` + `visudo -c`.

#### 2.3 `bin/remotelabz-worker-update.sh` — migrer les workers existants

Ajouter à la mise à jour (après le `git pull`) :

```bash
# Sudoers : recopie validée + bascule d'alternative
[ -f /etc/sudoers.d/remotelabz-worker ] && cp -a /etc/sudoers.d/remotelabz-worker "/etc/sudoers.d/remotelabz-worker.bak.$(date +%s)"
if visudo -cf "${SOURCE_DIR}/config/sudo/remotelabz-worker" 2>/dev/null; then
    cp "${SOURCE_DIR}/config/sudo/remotelabz-worker" /etc/sudoers.d/
    chmod 440 /etc/sudoers.d/remotelabz-worker
fi
update-alternatives --set sudo /usr/bin/sudo.ws || true
usermod -aG remotelabz-worker remotelabz-worker || true
```

> Si l'option « deux fichiers » est choisie (2.1), adapter les noms copiés.

#### 2.4 (Optionnel, à terme) Wrapper au lieu de globs

Si on veut un jour basculer tout le runtime sur sudo-rs, remplacer les globs LXC par un wrapper root (`/usr/local/sbin/remotelabz-lxc` qui valide l'action et le nom de conteneur puis `exec` la commande), autorisé par une seule ligne `NOPASSWD: /usr/local/sbin/remotelabz-lxc *`. Pas urgent tant que l'alternative `sudo.ws` est garantie.

### Phase 3 — Corrections côté front (`remotelabz`)

#### 3.1 `sudo -n` sur les commandes distantes (échec net et rapide)

`src/Service/Monitor/WorkerServiceMonitor.php` :

```php
$cmd = "sudo -n systemctl restart remotelabz-worker";   // start()
$cmd = "sudo -n systemctl stop remotelabz-worker";      // stop()
```

Avec `-n`, sudo échoue immédiatement avec « sudo: a password is required » au lieu du message TTY — plus lisible dans les logs et la UI.

#### 3.2 Remonter l'erreur distante dans le flash de la console admin

`WorkerServiceMonitor` : conserver le dernier message d'erreur et l'exposer.

```php
private $lastError = '';

// dans le catch de start()/stop() :
$this->lastError = $e->getMessage();
...
public function getLastError(): string
{
    return $this->lastError;
}
```

`ServiceController::stopServiceAction()` / `startServiceAction()` (branche `distant`) :

```php
$detail = method_exists($service, 'getLastError') ? trim($service->getLastError()) : '';
$detail = $detail !== '' ? ' — '.mb_substr($detail, 0, 200) : '';
$this->addFlash('danger', "Service ".$serviceName." doesn't stopped successfully".$detail);
```

(Les messages d'erreur sudo ne contiennent pas de secret ; la troncature évite un flash géant.)

#### 3.3 Vérifier le sudo au niveau de `ssh-connection-check`

`src/Service/Monitor/SshConnectionMonitor.php` : après l'authentification réussie, tester la capacité sudo du worker et ajouter les champs `sudo` / `sudo_error` au résultat par worker :

```php
$stream = ssh2_exec(
    $connection,
    'sudo -n systemctl status remotelabz-worker >/dev/null 2>&1; printf "__RC__:%s\n" "$?"'
);
// rc 0 (active), 3 (inactive), 4 (unité inconnue) => sudo OK
// rc 1 avec "password is required" dans la sortie => NOPASSWD manquant
```

Puis afficher dans le template de la page services (là où `ssh-connection-check` est rendu) un état par worker du type `SSH ok — sudo ok` / `SSH ok — sudo KO (mot de passe requis)`. Le problème devient ainsi **visible avant** de cliquer sur Stop, et s'applique à **tous** les workers en un coup d'œil.

#### 3.4 (Optionnel) Garde-fous

- Rendre les routes `/admin/service/start` et `/admin/service/stop` en `POST` + jet anti-CSRF (aujourd'hui en `GET` avec l'`ip` en query string : un lien malveillant peut stopper un worker). Hors périmètre de ce bug, mais signalé au passage.

### Phase 4 — Déploiement et vérification

1. **Worker** : merger les changements (2.1-2.3), puis appliquer sur **chaque** worker via le snippet de la phase 1 (ou attendre la prochaine mise à jour `remotelabz-worker-update.sh`) — commencer par `192.168.11.132`, puis les autres (liste = `config_workers` côté front).
2. **Front** : merger les changements (3.1-3.3), redémarrer PHP-FPM, tester.
3. **Tests fonctionnels** sur chaque worker :
   - console admin → **Stop** → flash « successfully stopped » ;
   - `systemctl is-active remotelabz-worker` sur le worker → `inactive` ;
   - console admin → **Start** → flash succès ; `is-active` → `active` ;
   - `journalctl -u remotelabz-worker -n 20` côté worker + `var/log/prod.log` (ou dev.log) côté front : plus d'`app.ERROR: Failed to stop service via ssh` ;
   - page `/admin/services` → `ssh-connection-check` : tous les workers « sudo ok ».
4. **Tests unitaires** (front) : `tests/Service/Monitor/WorkerServiceMonitorTest.php` — ajouter un cas « commande distante retourne `sudo: a password is required` » pour couvrir le message remonté.

---

## 5. Résumé des causes (TL;DR)

1. **Direct** : `sudo` sur le worker exige un mot de passe pour `systemctl stop remotelabz-worker` (aucune règle NOPASSWD applicable), et `ssh2_exec` du front ne fournit pas de terminal → échec immédiat.
2. **Profonde** (à confirmer au diagnostic §3, scénario le plus probable) : le worker `192.168.11.132` a un **sudo-rs** actif (Ubuntu 25.10/26.04) qui **ne lit pas les regex** du fichier `/etc/sudoers.d/remotelabz-worker` → toutes les règles du fichier sont mortes. Le script d'install bascule bien l'alternative vers GNU sudo (`sudo.ws`) **mais uniquement à l'installation**, sans installer le paquet GNU, sans vérification, et la **mise à jour du code ne migre jamais** les workers existants.
3. **Secondaires** : pas de remontée d'erreur utile dans la UI (flash générique), pas de contrôle proactif du sudo, `sudo` sans `-n`.

## 6. Notes de sécurité

- **Ne pas** « résoudre » le problème en allouant un PTY (`ssh2_shell`) et en saisissant le mot de passe de sudo : ça exposerait un secret d'admin via la stack web. La bonne posture est bien **NOPASSWD minimal** (unités limitées) sur le worker.
- Préférer une **liste explicite d'unités** aux regex/globs (moins de surface, compatible avec toutes les implémentations de sudo) ; les globs dans les arguments (`chown ... /var/lib/lxc/*`) sont en plus un point de vigilance classique (matching sur la ligne d'arguments complète).
- Toujours **seconde session SSH ouverte** + `visudo -c` avant/après toute modification de sudoers ou de l'alternative.
- Le fichier `/etc/sudoers.d/remotelabz-worker` doit rester sans `.` ni `~` dans le nom (les deux implémentations ignorent ces fichiers).
