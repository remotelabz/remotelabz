# Services systemd RemoteLabz

Ce répertoire contient les fichiers de configuration systemd pour tous les services
et timers de RemoteLabz.

## Récapitulatif des services

| Type | Nom | Description | Fréquence / Déclencheur |
|------|-----|-------------|------------------------|
| **Timer** | `remotelabz-clean-notification.timer` | Nettoyage des notifications lues | Quotidien à 2h00 UTC |
| **Service** | `remotelabz-clean-notification.service` | Exécute `app:notifications:clean` | Déclenché par le timer |
| **Timer** | `remotelabz-git-version-update.timer` | Mise à jour de la version Git | Toutes les heures (dès 30s après boot) |
| **Service** | `remotelabz-git-version-update.service` | Met à jour le cache de version | Déclenché par le timer |
| **Timer** | `remotelabz-route-monitor.timer` | Monitoring des routes des labs | Toutes les 5 minutes |
| **Service** | `remotelabz-route-monitor.service` | Vérifie la disponibilité des endpoints | Déclenché par le timer |
| **Timer** | `remotelabz-instance-reconcile.timer` | Récupération des devices bloqués en `starting` | Toutes les 5 minutes |
| **Service** | `remotelabz-instance-reconcile.service` | Exécute `app:instance:reconcile-starting` | Déclenché par le timer |
| **Timer** | `remotelabz-instance-ips.timer` | Collecte de l'IP des instances démarrées | Toutes les minutes |
| **Service** | `remotelabz-instance-ips.service` | Exécute `app:instance:collect-ips` | Déclenché par le timer |
| **Timer** | `remotelabz-login-logs.timer` | Nettoyage des logs de connexion | Quotidien à 2h00 UTC |
| **Service** | `remotelabz-login-logs.service` | Exécute `app:login-logs:clean` | Déclenché par le timer |
| **Timer** | `remotelabz-scheduled-actions.timer` | Exécution des actions planifiées (démarrage/arrêt de groupes, etc.) | Toutes les minutes |
| **Service** | `remotelabz-scheduled-actions.service` | Exécute `app:scheduled-actions:run` | Déclenché par le timer |
| **Daemon** | `remotelabz.service` | Consommateur de messages (messenger) | En continu (démarrage) |
| **Daemon** | `remotelabz-proxy.service` | Proxy de redirection | En continu (démarrage) |
| **Daemon** | `remotelabz-files-sync.service` | Synchronisation nocturne des fichiers de référence (service permanent, créneaux à 01:00 et 04:00 UTC, aucun run entre 06:00 et 20:00 UTC) | En continu (démarrage), planification interne — **aucun timer ni cron** |
| **Service** | `remotelabz-update.service` | Met à jour le front (`bin/remotelabz-update.sh`), lancé en root hors du sandbox d'Apache | Déclenché ponctuellement par la page Update (`systemctl start`, sans activation au boot) |

> **Important** : toutes les unités qui lancent `bin/console` s'exécutent
> sous l'utilisateur `www-data` (celui de l'application web). C'est
> volontaire : un seul utilisateur écrit dans `var/cache/prod/`, ce qui
> évite les erreurs `Failed to save key ... Permission denied` lorsque
> root et www-data écrivent alternativement dans le même cache.
> Exception : `remotelabz-update.service` s'exécute en root (installation des
> règles sudoers, liens systemd, configuration OpenVPN, redémarrage des
> services).

---

## Installation

### 1. Lier les fichiers dans /etc/systemd/system

```bash
cd /opt/remotelabz
for unit_file in bin/systemd/*.service bin/systemd/*.timer bin/systemd/*.socket bin/systemd/*.target bin/systemd/*.slice; do
    [ -f "$unit_file" ] || continue
    sudo ln -sfn "/opt/remotelabz/$unit_file" "/etc/systemd/system/${unit_file##*/}"
done
```

`bin/remotelabz-update.sh` crée/actualise ces liens à chaque mise à jour avant
le `daemon-reload`, afin que toute unité suivie dans `bin/systemd` soit chargée
par systemd et affichée dans la page de santé admin.

Les contrôles start/restart/stop de cette page utilisent les autorisations
strictement limitées de `config/sudo/remotelabz`. `bin/remotelabz-update.sh`
valide ce fichier, le déploie dans `/etc/sudoers.d/remotelabz` avec les
permissions `root:root 0440`, puis vérifie la configuration sudoers complète.

### 2. Recharger la configuration systemd

```bash
sudo systemctl daemon-reload
```

### 3. Activer et démarrer les services

#### Services en continu (démarrage automatique)

```bash
sudo systemctl enable --now remotelabz.service
sudo systemctl enable --now remotelabz-proxy.service
sudo systemctl enable --now remotelabz-files-sync.service
```

#### Timers de maintenance

```bash
sudo systemctl enable --now remotelabz-clean-notification.timer
sudo systemctl enable --now remotelabz-git-version-update.timer
sudo systemctl enable --now remotelabz-route-monitor.timer
sudo systemctl enable --now remotelabz-instance-reconcile.timer
sudo systemctl enable --now remotelabz-instance-ips.timer
sudo systemctl enable --now remotelabz-login-logs.timer
sudo systemctl enable --now remotelabz-scheduled-actions.timer
```

#### Service de monitoring des routes (avec timer)

```bash
sudo systemctl enable --now remotelabz-route-monitor.service
```

---

## Vérification

### Voir tous les timers activés

```bash
sudo systemctl list-timers --all | grep remotelabz
```

### Vérifier l'état des services

```bash
# Service en continu
sudo systemctl status remotelabz.service
sudo systemctl status remotelabz-proxy.service
sudo systemctl status remotelabz-files-sync.service

# Service de monitoring
sudo systemctl status remotelabz-route-monitor.service

# Timers
sudo systemctl status remotelabz-clean-notification.timer
sudo systemctl status remotelabz-git-version-update.timer
sudo systemctl status remotelabz-route-monitor.timer
sudo systemctl status remotelabz-instance-reconcile.timer
sudo systemctl status remotelabz-login-logs.timer
sudo systemctl status remotelabz-scheduled-actions.timer
```

### Voir les logs journalisés

```bash
# Logs du consommateur de messages
sudo journalctl -u remotelabz.service -f

# Logs du proxy
sudo systemctl status remotelabz-proxy.service

# Logs de la synchronisation nocturne des fichiers de référence
sudo journalctl -u remotelabz-files-sync.service --since yesterday

# Logs du monitoring des routes
sudo journalctl -u remotelabz-route-monitor.service -f

# Logs de la récupération des devices bloqués en starting
sudo journalctl -u remotelabz-instance-reconcile.service --since "1 hour ago"

# Logs du nettoyage des notifications
sudo journalctl -u remotelabz-clean-notification.service --since yesterday

# Logs du nettoyage des logs de connexion
sudo journalctl -u remotelabz-login-logs.service --since yesterday

# Logs des actions planifiées (exécutions de chaque minute)
sudo journalctl -u remotelabz-scheduled-actions.service --since "1 hour ago"

# Logs de la collecte d'IP (exécutions de chaque minute)
sudo journalctl -u remotelabz-instance-ips.service --since "1 hour ago"

# Logs de la mise à jour de version
sudo journalctl -u remotelabz-git-version-update.service --since yesterday
```

### Exécuter manuellement un service déclenché par timer

```bash
# Nettoyage des notifications
sudo systemctl start remotelabz-clean-notification.service

# Nettoyage des logs de connexion
sudo systemctl start remotelabz-login-logs.service

# Actions planifiées (immédiat)
sudo systemctl start remotelabz-scheduled-actions.service

# Mise à jour de version (immédiat)
sudo systemctl start remotelabz-git-version-update.service

# Récupération des devices bloqués en starting (immédiat)
sudo systemctl start remotelabz-instance-reconcile.service

# Collecte des IP d'instance (immédiat)
sudo systemctl start remotelabz-instance-ips.service
```

---

## Arrêter / Désactiver un service

### Arrêter temporairement (redémarrage le remettra en marche)

```bash
sudo systemctl stop remotelabz.service
sudo systemctl stop remotelabz-proxy.service
```

### Désactiver définitivement

```bash
# Pour un service en continu
sudo systemctl disable --now remotelabz.service

# Pour un timer
sudo systemctl disable --now remotelabz-clean-notification.timer
sudo systemctl disable --now remotelabz-git-version-update.timer
sudo systemctl disable --now remotelabz-route-monitor.timer
sudo systemctl disable --now remotelabz-instance-reconcile.timer
sudo systemctl disable --now remotelabz-instance-ips.timer
sudo systemctl disable --now remotelabz-login-logs.timer
sudo systemctl disable --now remotelabz-scheduled-actions.timer

# Pour un service avec timer
sudo systemctl disable --now remotelabz-route-monitor.service
```

### Supprimer les fichiers de configuration

```bash
sudo rm /etc/systemd/system/remotelabz*.service
sudo rm /etc/systemd/system/remotelabz*.timer
sudo systemctl daemon-reload
```

---

## Détails de chaque service

### 1. remotelabz.service — Consommateur de messages

```ini
Type=simple
Restart=always
RestartSec=5
ExecStart=/usr/bin/env php /opt/remotelabz/bin/console messenger:consume front --memory-limit=128M --time-limit=3600
```

Consomme les messages de la queue `front` via Symfony Messenger.
- Redémarre automatiquement en cas de crash (5s de délai)
- Limite mémoire : 128M (soft), 256M (hard)
- Consomme pendant 1h max avant de se recharger

### 2. remotelabz-proxy.service — Proxy de redirection

```ini
Type=simple
Restart=always
RestartSec=1
ExecStart=/usr/bin/env php /opt/remotelabz/bin/remotelabz-proxy
```

Gère la redirection des requêtes vers les labs.
- Redémarre instantanément en cas de crash (1s de délai)

### 3. remotelabz-route-monitor.timer/service — Monitoring des routes

```ini
Type=oneshot
ExecStart=/usr/bin/php /opt/remotelabz/bin/console app:route:monitor --no-interaction
```

Vérifie la disponibilité des endpoints des labs.
- La commande se termine après son exécution (oneshot) :
  `inactive (dead)` est l'état normal entre deux exécutions
- Relancé toutes les 5 minutes par le timer (`OnUnitActiveSec=5min`)
- Sur la page admin, il est affiché « active (via timer) » quand le
  timer est armé et que la dernière exécution a réussi

### 4. remotelabz-clean-notification.timer/service — Nettoyage des notifications

```ini
OnCalendar=*-*-* 02:00:00
Persistent=true
RandomizedDelaySec=10min
```

Supprime les notifications lues de plus de 30 jours.
- Exécute la commande : `php bin/console app:notifications:clean`
- Déclenché quotidiennement à 2h00 UTC ± 10 min
- Si le serveur était éteint, s'exécute au prochain démarrage

### 5. remotelabz-git-version-update.timer/service — Mise à jour de version

```ini
OnBootSec=30s
OnUnitActiveSec=1h
Persistent=true
```

Met à jour le cache de version Git.
- Exécute : `/opt/remotelabz/bin/remotelabz-git-version-update.sh`
- Exécuté 30s après le boot, puis toutes les heures

### 6. remotelabz-route-monitor.timer — Monitoring des routes

```ini
OnBootSec=1min
OnUnitActiveSec=5min
Unit=remotelabz-route-monitor.service
```

Déclenche le monitoring des routes toutes les 5 minutes.

### 7. remotelabz-login-logs.timer/service — Nettoyage des logs de connexion

```ini
OnCalendar=*-*-* 02:00:00
Persistent=true
RandomizedDelaySec=10min
```

Supprime les logs de connexion de plus d'1 an.
- Exécute la commande : `php bin/console app:login-logs:clean`
- Déclenché quotidiennement à 2h00 UTC ± 10 min
- Si le serveur était éteint, s'exécute au prochain démarrage

### 8. remotelabz-scheduled-actions.timer/service — Actions planifiées

```ini
OnBootSec=30s
OnUnitActiveSec=1min
Persistent=false
```

Exécute les actions planifiées arrivées à échéance
(`scheduled_at <= NOW()` et `status = pending`).
- Exécute la commande : `php bin/console app:scheduled-actions:run --no-interaction`
- 30 s après le boot, puis toutes les minutes
- Si une exécution dure plus d'une minute, le déclenchement suivant est
  ignoré (pas d'exécution en parallèle)
- Pas de rattrapage après un arrêt : la commande retrouve de toute façon
  les actions en attente au prochain passage
- `TimeoutStartSec=30min` : sécurité pour un gros démarrage de groupe

### 9. remotelabz-instance-reconcile.timer/service — Devices bloqués en starting

```ini
Type=oneshot
ExecStart=/usr/bin/php /opt/remotelabz/bin/console app:instance:reconcile-starting --no-interaction
```

```ini
OnBootSec=1min
OnUnitActiveSec=5min
Unit=remotelabz-instance-reconcile.service
```

Détecte les device instances bloqués en `starting` (le worker n'a jamais
renvoyé d'état) et les passe en `error` avec une notification à l'utilisateur.
- Exécute la commande : `php bin/console app:instance:reconcile-starting --no-interaction`
- Délai par défaut : un device est considéré bloqué après 10 minutes en
  `starting` (`--min-age=N` pour le modifier, `--dry-run` pour simuler)
- Relancé toutes les 5 minutes par le timer
- Nécessite la migration `device_instance.state_changed_at`

### 10. remotelabz-instance-ips.timer/service — Collecte de l'IP des instances

```ini
Type=oneshot
ExecStart=/usr/bin/php /opt/remotelabz/bin/console app:instance:collect-ips --no-interaction
```

```ini
OnBootSec=2min
OnUnitActiveSec=1min
Unit=remotelabz-instance-ips.service
```

Demande au worker l'IP des instances démarrées (couple de messages
`DeviceInfoRequestMessage` / `DeviceInfoMessage`) et la conserve dans Redis.
L'IP n'est jamais persistée en base.
- Exécute la commande : `php bin/console app:instance:collect-ips --no-interaction`
  (`--dry-run` pour simuler, `--max-age=N` pour changer la péremption)
- 2 min après le boot, puis toutes les minutes
- Le timer passe toutes les minutes, mais une entrée n'est redemandée que si
  elle est absente ou périmée : `INSTANCE_IP_MAX_AGE` secondes (600 = 10 min
  par défaut). La première IP arrive donc moins d'une minute après un démarrage.
- Un verrou anti-spam de 10 s empêche d'empiler les demandes sur une même
  instance
- Nécessite que le worker réponde au `DeviceInfoRequestMessage` (voir
  `doc/instance-ip-collection.md`)

### 11. remotelabz-files-sync.service — Synchronisation nocturne des fichiers de référence

```ini
Type=simple
Restart=always
RestartSec=10
ExecStart=/usr/bin/php /opt/remotelabz/bin/console app:files:sync-service --no-interaction
```

Service **permanent** qui assure la synchronisation worker → worker des
fichiers de référence (images QEMU, ISO, templates LXC), **une fois par nuit**.
- Exécute la commande longue durée `php bin/console app:files:sync-service`
- Le processus ne s'arrête jamais : il planifie lui-même ses passages en
  **UTC** à **01:00** puis **04:00** (le second sert de rattrapage/nouvel essai
  si le premier n'a pas réussi). **Aucun run entre 06:00 et 20:00 UTC**, ni
  entre 20:00 et 01:00 UTC : au-delà de 06:00 UTC il attend le créneau du
  lendemain à 01:00 UTC
- L'état est persisté dans `/opt/remotelabz/var/files-sync/state.json` (dernier
  succès, dernier essai, dernier statut) et l'historique des runs dans
  `/opt/remotelabz/var/files-sync/history.jsonl`. Un run n'est marqué réussi
  qu'après un code de sortie `EXIT_OK` ; en cas d'avertissement/erreur, un
  nouvel essai a lieu au créneau suivant (04:00 UTC) s'il est encore dans la
  fenêtre
- En cas d'avertissement ou d'erreur : log applicatif (`warning`/`error`),
  entrée dans le journal et **e-mail d'alerte aux administrateurs**
  (repli sur `CONTACT_MAIL` s'il n'y a aucun administrateur)
- Le journal et l'état sont consultables sur la page
  `/admin/reference-files` (section « Nightly synchronization »)
- Gère proprement `SIGTERM`/`SIGINT` (fin des copies en vol, libération du
  verrou)
- **Aucun timer systemd, aucun cron, aucune intégration dans
  `CronNightlyCommand`** : ce service est l'unique planificateur des copies
  worker → worker (voir `doc/reference-files-workers-sync.md` § 8.1)
- `After=... remotelabz.service` : le consumer doit tourner pour traiter les
  acquittements pendant le run
- `PrivateTmp=yes` est sans effet ici (le service n'utilise pas le
  répertoire d'upload Apache)
- Un run manuel simultané (`app:files:sync`) est bloqué par le verrou
  `var/lock/reference-files-sync.lock`

```bash
# Exécution ponctuelle / diagnostic (bloquée si le service est en run)
php bin/console app:files:sync --dry-run
php bin/console app:files:sync --worker=10.0.0.5 --type=iso
```

---

## Migration depuis le cron

Les anciens jobs de `/etc/cron.d/remotelabz-cron` (exécutés sous **root**,
source d'erreurs `Permission denied` sur le cache) sont remplacés par ces
timers, exécutés sous `www-data`. Sur un serveur existant :

```bash
# 1. Supprimer l'ancien cron
sudo rm /etc/cron.d/remotelabz-cron

# 2. Corriger la propriété du cache (les fichiers écrits par root)
sudo chown -R www-data:www-data /opt/remotelabz/var/cache/prod

# 3. Recharger et (re)démarrer les unités modifiées
sudo systemctl daemon-reload
sudo systemctl restart remotelabz.service remotelabz-route-monitor.service
sudo systemctl enable --now remotelabz-scheduled-actions.timer
```

---

## Commandes utilitaires

```bash
# Lister tous les timers systemd
sudo systemctl list-timers --all

# Redémarrer un service
sudo systemctl restart remotelabz.service

# Relire la configuration après modification
sudo systemctl daemon-reload

# Voir les erreurs récentes d'un service
sudo journalctl -u remotelabz.service -p err --no-pager

# Suivre les logs en temps réel
sudo journalctl -u remotelabz.service -f

# Redémarrer tous les services RemoteLabz
sudo systemctl restart remotelabz.service remotelabz-proxy.service
```
