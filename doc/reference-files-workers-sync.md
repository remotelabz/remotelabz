# Distribution des images/ISO vers les workers et synchronisation nocturne

> **Statut** : document de conception / feuille de route.
>
> **Périmètre** :
> - front : `/home/florent/remotelabz` ;
> - workers : `/home/florent/remotelabz-worker` ;
> - contrat partagé : `remotelabz-message-bundle`.
>
> **Objectifs** :
> 1. qu'un upload d'image QEMU ou d'ISO ne reste pas durablement sur le disque du front ;
> 2. que tous les workers disposent des images de référence (QEMU, LXC, ISO) ;
> 3. que la réplication **worker → worker** soit planifiée **une seule fois par nuit** ;
> 4. réutiliser en priorité les messages existants du bundle avant d'en créer de nouveaux.
>
> **Prérequis déjà traités côté front/local** : limites PHP/Apache, répertoire temporaire
> hors `PrivateTmp`, `LimitRequestBody 0` (voir § 6.7). Le déploiement de production doit
> encore appliquer ces mêmes réglages.

---

## 1. Résumé de la stratégie

1. **Le front devient une zone de dépôt temporaire**, pas le stockage de référence.
   Un fichier uploadé y est conservé le temps de sa distribution initiale vers les
   workers, puis supprimé du disque du front.
2. **Les workers sont le stockage de référence.** Chaque image QEMU, ISO et image de
   base LXC doit exister sur chaque worker disponible.
3. **La distribution initiale** d'un nouvel upload reste immédiate et directe
   front → worker via `ACTION_COPYFROMFRONT` (déjà en place). Ce n'est pas une
   synchronisation worker → worker : elle est autorisée hors nuit.
4. **La réplication worker → worker est strictement nocturne**, une fois par jour,
   assurée par un **service systemd permanent** dédié (`remotelabz-files-sync.service`,
   `Type=simple`) — **sans timer ni cron** — qui déclenche en interne la synchronisation
   (`app:files:sync-service`) une fois par nuit. Elle réutilise
   `ACTION_COPY2WORKER_DEV` (étendue aux ISO) et les états existants.
5. **Une base de suivi côté front** (`reference_file` + `worker_file`) mémorise, pour
   chaque fichier de référence et chaque worker, l'état de la copie, la taille, le
   hash éventuel et les erreurs. C'est cette table qui autorise la purge du front
   **uniquement après confirmation d'au moins une copie worker**.
6. **Aucun nouveau message n'est nécessaire** : les actions et états existants du bundle
   couvrent les besoins ; seuls les contenus JSON/options sont enrichis de champs
   optionnels rétrocompatibles. L'inventaire worker est exposé par l'endpoint HTTP
   `/os` existant, étendu aux ISO.

---

## 2. État des lieux

### 2.1 Flux actuels

#### Upload d'une image QEMU

1. Le navigateur envoie le fichier à `POST /api/images/upload`
   (`OperatingSystemController::upload()`).
2. Le controller convertit éventuellement l'OVA en QCOW2 puis déplace le fichier dans
   `public/uploads/images/<filename>`.
3. À la validation du formulaire (`newAction()` / `editAction()`), l'entité
   `OperatingSystem` est enregistrée avec `imageFilename`.
4. `Files2WorkerManager::copyFileToAllWorkers('image', $filename)` envoie, pour chaque
   `ConfigWorker`, un `InstanceActionMessage::ACTION_COPYFROMFRONT` sur la queue AMQP
   du worker (`AmqpStamp($worker->getIPv4())`).
5. Chaque worker exécute `InstanceManager::copyFromFront()` : téléchargement HTTP(S)
   depuis `https://{front}/uploads/images/{filename}` vers
   `/opt/remotelabz-worker/images/{filename}`, puis renvoie
   `InstanceStateMessage::STATE_FILE_COPIED`.
6. `InstanceStateMessageHandler` se contente de journaliser/notifier ; **le fichier
   source du front n'est jamais supprimé**.

#### Upload d'une ISO

Même schéma avec `POST /api/isos/upload` → `public/uploads/iso/<filename>` →
`IsoController` → `copyFileToAllWorkers('iso', $filename)` →
`copyFromFront()` avec `download_iso()` (qui gère déjà `.part` et la reprise HTTP
`Range`) → `STATE_FILE_COPIED`.

#### Images LXC

Les OS LXC n'ont pas de fichier uploadé sur le front : `newLxcAction()` crée une entité
`OperatingSystem` avec `imageFilename = <nom du template>`. Le conteneur de base est
créé à la demande par le worker (`lxc_create`) lors du premier démarrage, puis cloné
pour les instances. La réplication existante utilise
`ACTION_COPY2WORKER_DEV` (`copy2worker()` côté worker, branche `lxc`).

#### Synchronisation existante

- `ConfigWorkerController::updateAction()` déclenche, lorsqu'un worker est activé, une
  comparaison via `GET /os` et des `ACTION_COPY2WORKER_DEV` pour les images QEMU/LXC
  manquantes (fallback front si le fichier existe localement).
- `InstanceManager::Sync2OS()` côté front envoie des `ACTION_COPY2WORKER_DEV` vers les
  autres workers après un export de device.
- `CronNightlyCommand` (`app:cron:nightly`) ne fait que le nettoyage des login logs et
  des réseaux orphelins ; il n'y a pas de service systemd dédié à la synchronisation des
  fichiers dans `bin/systemd/` (et la synchronisation ne doit pas être ajoutée à un
  cron).
- `GET /os` côté worker renvoie `IP`, `lxc` (sortie de `sudo lxc-ls`) et `qemu`
  (`ls /opt/remotelabz-worker/images/`), **mais pas les ISO**.

### 2.2 Limites et bugs constatés

| Problème | Conséquence |
|---|---|
| Le front ne supprime jamais les fichiers après copie | Saturation disque du front à terme |
| Aucune trace d'acquittement par worker/fichier | Impossible de savoir si tous les workers ont le fichier, ni de purger sûrement |
| `copyFileToAllWorkers()` envoie à tous les `ConfigWorker`, même indisponibles | Messages en attente dans les queues ; download ultérieur d'un fichier front supprimé |
| Aucune reprise en cas d'échec transitoire ou de worker hors ligne | Un worker peut rester incomplet indéfiniment |
| `ConfigWorkerController` et `Sync2OS()` copient worker → worker en journée | Ne respecte pas « synchronisation uniquement la nuit » |
| `GET /os` ne liste pas les ISO | Impossible de vérifier la présence des ISO sur un worker |
| `copy2worker()` ne gère pas les ISO et utilise `/opt/remotelabz-worker/images/` en dur | ISO non répliquables worker → worker ; chemins fragiles |
| `copy2worker()` QEMU utilise `rsync --partial` directement vers le nom final | Un fichier partiel peut être vu comme présent par `/os` |
| `copyFromFront()` QEMU passe par `download_http_image()` qui charge tout le fichier en mémoire (`CURLOPT_RETURNTRANSFER`) | Risque d'OOM sur les images de plusieurs Go |
| `download_iso()` suppose qu'un fichier final existant est complet ; `download_with_range()` accepte HTTP 200 lors d'une reprise | Fichier corrompu/complet non vérifié ou concaténé à tort |
| `OperatingSystemController::delete()` / `IsoController::delete()` ne propage la suppression que si le fichier local existe encore | Après purge du front, les fichiers ne seraient jamais supprimés des workers |
| `STATE_OS_COPIED` / `STATE_ISO_COPIED` ne sont pas traités explicitement côté front | Pas de suivi exploitable des copies worker → worker |
| `ACTION_RENAMEISO` est déclaré dans le bundle mais pas implémenté côté worker | Renommage ISO non propagé |
| LXC : `lxc-ls` renvoie aussi les conteneurs d'instances | Ne pas confondre images de référence et instances de lab |
| Branches d'erreur LXC de `copy2worker()` utilisent des variables non définies (`$deviceInstance`, etc.) | Logs/erreurs PHP, diagnostic difficile |
| Fichiers temporaires d'upload abandonnés (formulaire jamais validé) | Encombrement résiduel du front |

---

## 3. Architecture cible

### 3.1 Principe

```
        Upload (image/ISO)
               │
               ▼
   ┌───────────────────────┐   ACTION_COPYFROMFRONT    ┌──────────────────┐
   │ Front (staging)       │ ────────────────────────► │ Worker A         │
   │ public/uploads/...    │                           │ /images /iso     │
   │ + catalogue PostgreSQL│ ◄──────────────────────── │ STATE_FILE_COPIED│
   └──────────┬────────────┘                           └──────────────────┘
              │                                                  │
              │ purge du fichier front                           │
              │ après acks workers disponibles                   │
              │                                                  │
              │   chaque nuit à 01:00/04:00 UTC (service)        │
              │   remotelabz-files-sync.service                  ▼
              │   ACTION_COPY2WORKER_DEV                 ┌──────────────────┐
              └────────────────────────────────────────► │ Worker B / C     │
                                                         │ /images /iso/lxc │
                                                         └──────────────────┘
```

- **Front** : portail web, base de données, orchestrateur des messages et zone de dépôt
  temporaire. Il connaît la liste des fichiers de référence et l'état de leur
  distribution.
- **Workers** : conservent toutes les images de référence. Ils n'ont pas de base de
  données ; leur inventaire est leur système de fichiers (plus `lxc-ls`).
- **AMQP** : transport des ordres et acquittements, inchangé.
- **Base front** : source de vérité pour **quels fichiers de référence doivent exister**
  (entités `OperatingSystem` et `Iso`) et pour **où ils ont été copiés**
  (`reference_file`, `worker_file`).

### 3.2 Types de fichiers et chemins

| Type logique | Entité front | Chemin front (staging) | URL front | Chemin worker | Hyperviseur |
|---|---|---|---|---|---|
| Image QEMU | `OperatingSystem.imageFilename` | `public/uploads/images/<filename>` | `https://{front}/uploads/images/<filename>` | `<worker>/images/<filename>` | `qemu` |
| ISO | `Iso.filename` | `public/uploads/iso/<filename>` | `https://{front}/uploads/iso/<filename>` | `<worker>/iso/<filename>` | n/a |
| Template LXC de base | `OperatingSystem.imageFilename` | aucun fichier front | n/a | conteneur LXC `/var/lib/lxc/<filename>` | `lxc` |

`<worker>` = `kernel.project_dir` côté worker (par défaut `/opt/remotelabz-worker`).
Les fichiers ne doivent jamais contenir de chemin (`/`, `..`) : seul le basename est
accepté.

Les OS définis par une **URL externe** (`OperatingSystem.imageUrl`,
`Iso.filename_url`) ne font pas partie du catalogue distribué/synchronisé : le worker
les télécharge directement à la demande. Les hyperviseurs `natif` / OS `Service` ne font
pas partie des images de référence à répliquer.

### 3.3 Cycle de vie d'un fichier uploadé

#### Création

1. L'utilisateur uploade le fichier : le front le stocke dans la zone de staging
   (`public/uploads/images` ou `public/uploads/iso`) avec un nom unique.
2. À la validation du formulaire, l'entité métier (`OperatingSystem` ou `Iso`) est
   créée/mise à jour **et flushée**.
3. Le service front enregistre un `reference_file` (type, filename, taille, SHA256
   optionnel, origine `upload_front`, révision unique) et crée des lignes `worker_file`
   pour les workers ciblés.
4. Le front envoie `ACTION_COPYFROMFRONT` aux workers **disponibles** (ou à tous ceux
   qui répondent à `/os`). Le fichier reste sur le front pendant les copies.
5. À chaque `STATE_FILE_COPIED` reçu, le front met à jour la ligne `worker_file`
   correspondante. Les échecs sont mémorisés (`error`, `last_error`, `attempts`).
6. Lorsque tous les workers disponibles ciblés ont confirmé (et qu'au moins un worker
   possède le fichier), le front supprime le fichier de son disque et renseigne
   `reference_file.front_purged_at`. Le catalogue et les lignes `worker_file` restent.

> **Règle de sécurité absolue** : ne jamais supprimer le fichier du front s'il n'existe
> aucune confirmation de copie sur au moins un worker. Si aucun worker n'est disponible
> ou si toutes les copies échouent, le fichier reste sur le front (et est repris plus
> tard, au plus tard par le job nocturne).

#### Remplacement (édition)

- Un nouvel upload crée un nouveau `filename` (nom unique) et une nouvelle révision de
  `reference_file`.
- L'ancien fichier est retiré du catalogue et sa suppression est propagée à **tous** les
  workers via `ACTION_DELETEOS` / `ACTION_DELETEISO`, **même si le fichier front a déjà
  été purgé**.
- Les acquittements retardés de l'ancienne révision sont ignorés (comparaison de
  `revision`).

#### Suppression

- Supprimer l'entité `OperatingSystem` / `Iso` doit toujours envoyer l'ordre de
  suppression à tous les workers à partir du `filename` en base, indépendamment de la
  présence du fichier sur le front.
- Le catalogue marque alors le fichier `deleted` / supprime les lignes de suivi après
  acquittement (ou laisse une trace pour audit).

### 3.4 Synchronisation nocturne

Une fois par nuit, le front compare le catalogue (`reference_file` + inventaire `/os`
de chaque worker) et envoie des `ACTION_COPY2WORKER_DEV` depuis un worker qui possède le
fichier vers les workers qui ne l'ont pas. Voir § 8.

---

## 4. Catalogue et suivi en base (front)

Deux tables suffisent ; elles sont propres au front et ne concernent pas les workers.

### 4.1 `reference_file`

Un enregistrement par fichier de référence (unicité `file_type + filename`).

| Colonne | Type | Rôle |
|---|---|---|
| `id` | int PK | — |
| `file_type` | varchar(16) | `image`, `iso`, `lxc` |
| `filename` | varchar(255) | Nom de fichier ou nom du template LXC |
| `size_bytes` | bigint nullable | Taille attendue (facultative pour LXC) |
| `sha256` | char(64) nullable | Empreinte attendue si calculée |
| `origin` | varchar(32) | `upload_front`, `worker_export`, `lxc_base` |
| `revision` | char(36) / int | Jeton de révision pour ignorer les acquittements obsolètes |
| `front_purged_at` | datetime nullable | Date de suppression du fichier sur le front |
| `status` | varchar(24) | `staged`, `distributing`, `distributed`, `front_purged`, `deleted`, `missing` |
| `created_at` / `updated_at` | datetime | Audit |

### 4.2 `worker_file`

Un enregistrement par couple (`reference_file_id`, `worker_id`).

| Colonne | Type | Rôle |
|---|---|---|
| `id` | int PK | — |
| `reference_file_id` | FK | Vers `reference_file` (cascade delete) |
| `worker_id` | FK | Vers `config_worker` (cascade delete) |
| `status` | varchar(16) | `pending`, `copying`, `copied`, `missing`, `error`, `deleted` |
| `source` | varchar(32) | `front` ou `worker:<ip>` |
| `observed_size` | bigint nullable | Taille constatée par le worker |
| `observed_sha256` | char(64) nullable | Hash constaté si fourni |
| `attempts` | int default 0 | Nombre de tentatives |
| `last_error` | text nullable | Dernière erreur |
| `copied_at` | datetime nullable | Confirmation de copie |
| `last_verified_at` | datetime nullable | Dernier inventaire / contrôle nocturne |

Contrainte unique : `(reference_file_id, worker_id)`.
Index utiles : `(file_type, filename)`, `(worker_id, status)`.

### 4.3 Workers ciblés et règle de purge

- À l'upload, le front cible les workers marqués `available = 1` et joignables via
  `/os`. Les workers indisponibles sont simplement laissés en `pending`/`missing` :
  ils seront rattrapés par la synchronisation nocturne worker → worker.
- Un worker ciblé passe `pending` → `copying` (dispatch) → `copied` ou `error`.
- **Purge du fichier front autorisée si** :
  1. `reference_file.revision` est toujours la révision courante et l'entité pointe
     toujours vers ce `filename` ;
  2. au moins une ligne `worker_file` est `copied` (il existe une graine) ;
  3. tous les workers ciblés lors de la distribution initiale sont dans un état
     terminal (`copied` ou `error`) ;
  4. en cas d'`error` (ou de worker non joignable), le fichier peut être conservé
     jusqu'à la prochaine exécution nocturne, qui réessaie via worker → worker (ou
     front → worker en dernier recours). Une durée de rétention maximale configurable
     (ex. 7 jours) doit déclencher une alerte admin si le fichier n'a pas pu être purgé.
- Le calcul de `sha256` est recommandé mais peut être optionnel pour ne pas bloquer les
  uploads très volumineux ; au minimum, vérifier la **taille** de bout en bout. Si le
  hash est calculé côté front, les workers le vérifient après copie et le renvoient
  dans l'acquittement.

### 4.4 Cohérence avec les entités métier

- `OperatingSystem` (QEMU) et `Iso` restent la source de vérité fonctionnelle ; le
  catalogue `reference_file` est synchronisé à leurs créations/modifications/suppressions
  (dans la même transaction autant que possible).
- La commande nocturne fait un **rapprochement de catalogue** au début de chaque run :
  elle crée les `reference_file` manquants (ex. OS exporté par un worker) et marque
  `deleted` ceux qui n'ont plus d'entité correspondante. Cela répare les dérives.

---

## 5. Protocole de messages — réutilisation du bundle existant

### 5.1 Bilan des messages disponibles

| Besoin | Message existant | État | Réutilisation retenue |
|---|---|---|---|
| Front → worker : télécharger un fichier | `InstanceActionMessage::ACTION_COPYFROMFRONT` (`copyfromfront`) | Implémenté | **Oui**, pour la distribution initiale et le rattrapage front → worker |
| Acquittement front → worker | `InstanceStateMessage::STATE_FILE_COPIED` (`file_copied`) | Implémenté | **Oui**, enrichi de champs optionnels |
| Worker → worker : copier une image QEMU/LXC | `InstanceActionMessage::ACTION_COPY2WORKER_DEV` (`copy_os`) | Implémenté | **Oui**, pour la synchro nocturne |
| Worker → worker : copier une ISO | même action, étendue | À étendre côté worker | **Oui**, avec `file_type = iso` |
| Acquittement worker → worker OS | `InstanceStateMessage::STATE_OS_COPIED` (`os_copied`) | Constante existante | **Oui** |
| Acquittement worker → worker ISO | `InstanceStateMessage::STATE_ISO_COPIED` (`iso_copied`) | Constante existante, non utilisée | **Oui** |
| Suppression OS | `ACTION_DELETEOS` / `STATE_OS_DELETED` | Implémenté | **Oui** |
| Suppression ISO | `ACTION_DELETEISO` / `STATE_ISO_DELETED` | Implémenté | **Oui** |
| Renommage OS | `ACTION_RENAMEOS` | Implémenté | **Oui** |
| Renommage ISO | `ACTION_RENAMEISO` | Déclaré, non implémenté | **À implémenter côté worker** ou remplacer par suppression + copie |
| Inventaire worker | `GET /os` (HTTP, hors bundle) | Partiel (QEMU/LXC) | **Étendre** à `iso` et aux infos de taille ; pas de nouveau message |
| Erreur | `InstanceStateMessage::STATE_ERROR` + options | Implémenté | **Oui**, ajouter le suivi en base |

**Conclusion : aucun nouveau message ni nouvelle constante n'est nécessaire dans
`remotelabz-message-bundle`.** Les classes existantes sont conservées telles quelles ;
seuls les JSON de `content` et les tableaux `options` gagnent des clés optionnelles.
Cela évite le problème de compatibilité des classes sérialisées en PHP natif (ordre de
déploiement bundle/workers/front) et réduit la surface de test.

### 5.2 Distribution initiale front → worker

Action : `InstanceActionMessage` avec `action = ACTION_COPYFROMFRONT`, `uuid = ""`
(comme actuellement), routée avec `AmqpStamp(<ip_worker>)`.

`content` (JSON) :

```json
{
  "filename": "noble-6b1d7a2934ac9.qcow2",
  "file_type": "image",
  "worker_ip": "192.168.11.132",
  "user_id": "42",
  "reference_id": 12,
  "revision": "9d0d7b1e-8f8e-4d0e-a3c6-0f4c2a1b7e11",
  "expected_size": 4294967296,
  "sha256": "0123abcd... (optionnel)"
}
```

- `file_type` : `image` ou `iso`.
- `user_id` : null pour une action automatique (pas de notification utilisateur).
- `reference_id` / `revision` / `expected_size` / `sha256` : optionnels ; un ancien
  worker ignore simplement les clés inconnues.

Réponse du worker (`InstanceStateMessage`, `type = device`, `uuid = filename`) :

```json
{
  "state": "file_copied",
  "options": {
    "state": "copyfromfront",
    "worker_ip": "192.168.11.132",
    "user_id": "42",
    "file_type": "image",
    "filename": "noble-6b1d7a2934ac9.qcow2",
    "local_path": "/opt/remotelabz-worker/images/noble-6b1d7a2934ac9.qcow2",
    "size": 4294967296,
    "sha256": "0123abcd...",
    "reference_id": 12,
    "revision": "9d0d7b1e-8f8e-4d0e-a3c6-0f4c2a1b7e11"
  }
}
```

En cas d'échec : `state = error`, `options.state = copyfromfront`, mêmes clés
(`worker_ip`, `user_id`, `file_type`, `filename`, `reference_id`, `revision`) +
`error`. Le worker doit toujours renvoyer un message (jamais laisser le front attendre
sans réponse).

### 5.3 Synchronisation nocturne worker → worker

Action : `InstanceActionMessage` avec `action = ACTION_COPY2WORKER_DEV`, routée vers
la **queue du worker source** (`AmqpStamp(<ip_source>)`) qui exécutera la copie vers
la destination.

`content` (JSON) :

```json
{
  "Worker_Dest_IP": "192.168.11.133",
  "os_imagename": "noble-6b1d7a2934ac9.qcow2",
  "hypervisor": "qemu",
  "file_type": "image",
  "filename": "noble-6b1d7a2934ac9.qcow2",
  "reference_id": 12,
  "revision": "9d0d7b1e-8f8e-4d0e-a3c6-0f4c2a1b7e11",
  "expected_size": 4294967296,
  "sha256": "0123abcd... (optionnel)"
}
```

- On conserve `Worker_Dest_IP` et `os_imagename` pour la rétrocompatibilité avec le code
  actuel.
- Pour une image QEMU : `file_type = image`, `hypervisor = qemu`.
- Pour un template LXC : `file_type = image` (ou `lxc`), `hypervisor = lxc`,
  `os_imagename = nom du conteneur de base`.
- Pour une ISO : `file_type = iso`, `hypervisor = iso`, `os_imagename = filename`.
  Le worker doit router selon `file_type` **et** accepter l'ancien format sans
  `file_type` (déduit de `hypervisor`).

Réponse :

- QEMU/LXC : `STATE_OS_COPIED` avec
  `options = { state: "copy_os", worker_dest_ip, file_type, filename, reference_id, revision, size, sha256? }`.
- ISO : `STATE_ISO_COPIED` avec les mêmes options (`state: "copy_os"`).
- Erreur : `STATE_ERROR`, `options.state = "copy_os"`, `worker_dest_ip`, `file_type`,
  `filename`, `reference_id`, `revision`, `error`.

### 5.4 Traitement front des acquittements

À ajouter dans `InstanceStateMessageHandler` (actuellement seuls
`STATE_FILE_COPIED`, `STATE_OS_DELETED`, `STATE_ISO_DELETED` sont traités
explicitement) :

- **`STATE_FILE_COPIED`** : retrouver `worker_file` par
  `(reference_id/revision, worker_id)` (ou à défaut `file_type + filename + worker_ip`),
  passer à `copied`, enregistrer taille/hash/date, puis déclencher la vérification de
  purge du fichier front. Notifier l'utilisateur uniquement si `user_id` est non nul et
  qu'il s'agit d'une action utilisateur.
- **`STATE_OS_COPIED` / `STATE_ISO_COPIED`** : même mise à jour pour le worker
  `worker_dest_ip` d'une copie worker → worker ; pas de notification utilisateur pour
  une synchronisation nocturne.
- **`STATE_ERROR`** : si `options.state` vaut `copyfromfront` ou `copy_os`, mettre à jour
  la ligne `worker_file` concernée en `error` (`attempts++`, `last_error`), journaliser,
  et notifier les administrateurs si c'est une copie automatique/nocturne ; conserver
  la notification utilisateur existante pour les copies initiées par un utilisateur.
- **`STATE_OS_DELETED` / `STATE_ISO_DELETED`** : marquer la ligne `worker_file` en
  `deleted` (ou la supprimer) ; ne pas utiliser le `filename` d'un message obsolète pour
  supprimer une autre révision.
- Ignorer tout acquittement dont `revision` ne correspond plus à la révision courante
  du `reference_file` (fichier remplacé/supprimé entre-temps).

### 5.5 Compatibilité et ordre de déploiement

- Le bundle n'est pas modifié : aucune nouvelle classe sérialisée n'apparaît.
- Les workers doivent être déployés **avant** le front qui active la synchro nocturne,
  afin qu'ils sachent traiter `file_type = iso` et les champs optionnels.
- Un ancien worker qui recevrait une copie ISO worker → worker répondrait
  `STATE_ERROR` (`unknow hypervisor`) sans casser la file ; le job nocturne le
  marquera en erreur et réessaiera après mise à jour.
- Les champs ajoutés dans `content`/`options` sont ignorés par un ancien consommateur
  (`json_decode` en tableau associatif) ; ne jamais rendre un nouveau champ obligatoire
  côté réception.

---

## 6. Travaux côté front

### 6.1 Service `ReferenceFileManager` (ou `FileDistributionManager`)

Créer un service central (ex. `App\Service\ReferenceFileManager`) qui encapsule :

- `registerUploadedFile(string $type, string $filename, ?string $sha256 = null)` :
  crée/met à jour `reference_file` avec `revision` unique, taille, `origin=upload_front`.
- `dispatchInitialDistribution(ReferenceFile $ref, ?string $userId = null)` :
  sélectionne les workers disponibles, crée les lignes `worker_file`, envoie
  `ACTION_COPYFROMFRONT` à chacun avec le JSON du § 5.2, marque les lignes
  `copying`/`pending`.
- `markCopied(...)`, `markError(...)`, `markDeleted(...)` appelés par le handler des
  états.
- `tryPurgeFrontFile(ReferenceFile $ref)` : applique les règles du § 4.3, supprime
  physiquement `image_directory/<filename>` ou `iso_directory/<filename>`, met à jour
  `front_purged_at` et `status`.
- `registerDeletion(string $type, string $filename)` : envoie `ACTION_DELETEOS` /
  `ACTION_DELETEISO` à **tous** les workers et met à jour le catalogue.
- `deleteOrphanUploads(): int` : supprime les fichiers du staging non référencés et plus
  vieux qu'un TTL (ex. 24 h), ainsi que les `.part` résiduels.

`Files2WorkerManager` peut soit déléguer à ce service, soit être enrichi pour garder la
logique de dispatch et ajouter le suivi ; éviter de dupliquer la logique de sélection
des workers et de purge.

Points d'attention :

- Le calcul de `sha256` (si activé) doit être fait une seule fois, après conversion OVA
  éventuelle, et avant la purge ; ne pas le recalculer à chaque acquittement.
- Protéger les noms de fichiers (`basename`, regex `^[A-Za-z0-9._-]+$`, interdiction de
  `..`) avant toute suppression/commande.
- Ne jamais supprimer un fichier si aucune ligne `worker_file` n'est `copied`.

### 6.2 Controllers d'upload / édition / suppression

#### `OperatingSystemController`

- `upload()` : inchangé sur le stockage staging, mais conserver le nom généré et la
  taille ; éventuellement calculer le hash après conversion.
- `newAction()` :
  - **persister et flusher** l'entité `OperatingSystem` avant de dispatcher la copie
    (pour disposer de l'ID et garantir que l'entité existe si un acquittement arrive
    immédiatement) ;
  - appeler `ReferenceFileManager::registerUploadedFile('image', $uploadedFilename)` puis
    `dispatchInitialDistribution()` au lieu de l'actuel `copyFileToAllWorkers()` avant
    flush ;
  - ne rien supprimer localement dans le controller : la purge est centralisée.
- `editAction()` :
  - en cas de nouvel upload, enregistrer le nouveau `reference_file`, propager la
    suppression de l'ancien `filename` via `registerDeletion('image', $oldFilename)` même
    si le fichier front n'existe plus, puis distribuer le nouveau fichier ;
  - ne plus appeler `unlink($old_file_path)` directement dans le controller ;
  - vérifier le cas URL/filename only (changement de mode).
- `delete()` :
  - appeler `registerDeletion('image', $operatingSystemFilename)` **hors**
    `if (file_exists($file))` ; supprimer le fichier front s'il existe encore ;
  - pour LXC, appeler la suppression worker (`ACTION_DELETEOS`, hyperviseur `lxc`)
    comme actuellement, sans supposer un fichier front.

#### `IsoController`

- `new()` : persister/flusher l'entité `Iso`, puis enregistrer et distribuer l'ISO
  (`type=iso`) ; ne plus dépendre du fichier front pour la suite.
- `edit()` : nouvel upload → enregistrer/distribuer le nouveau ; supprimer l'ancien sur
  tous les workers même si le fichier front a été purgé. Le renommage
  `filename -> new_filename` doit mettre à jour `reference_file` et propager le
  renommage (`ACTION_RENAMEISO` une fois implémenté) ou faire suppression + copie ; ne
  pas laisser l'ancien nom sur les workers.
- `delete()` : appeler `registerDeletion('iso', $filename)` **même si** `is_file($file)`
  est faux (cas après purge).
- `deleteTempFile()` / `deleteLocalTempFile()` : inchangés pour l'annulation d'un
  formulaire (fichier jamais rattaché à une entité).

### 6.3 `InstanceStateMessageHandler`

- Ajouter une dépendance vers `ReferenceFileManager`.
- Traiter les états et options décrits au § 5.4.
- Rendre l'accès aux options défensif (`$options['state'] ?? null`), car des messages
  anciens/partiels peuvent arriver.
- Séparer les notifications : les copies automatiques/nocturnes ne doivent pas générer
  de notification `success` pour un utilisateur imaginaire ; utiliser le log et, en cas
  d'erreur persistante, une notification administrateur.
- Le traitement des messages `TYPE_DEVICE` avec `uuid` = filename reste inchangé (pas
  d'instance en base pour ces copies), mais le handler doit retrouver la référence par
  `reference_id`/`filename` et non par `uuid` seul.

### 6.4 Supprimer les copies worker → worker hors nuit

Pour respecter « synchronisation uniquement la nuit, une fois par jour » :

- **`ConfigWorkerController::updateAction()`** : retirer la boucle de synchronisation
  immédiate QEMU/LXC déclenchée à l'activation d'un worker (section qui parcourt
  `$operatingSystems` et dispatch `ACTION_COPY2WORKER_DEV`). À la place :
  - vérifier la disponibilité via `/os` comme aujourd'hui ;
  - mettre à jour `available` ;
  - éventuellement rafraîchir les lignes `worker_file` (`missing`/`pending`) pour que le
    job nocturne les prenne en compte ;
  - ne lancer aucune copie worker → worker immédiate.
- **`InstanceManager::Sync2OS()`** : ne plus dispatcher immédiatement les copies après
  un export de device. Deux options :
  1. marquer l'OS exporté (`origin=worker_export`, `source_worker_ip` dans
     `reference_file`) et laisser le service nocturne de synchronisation le répliquer
     la nuit suivante ;
  2. si l'immédiateté est indispensable, remplacer la copie worker → worker par une
     copie front → worker **uniquement si le front possède le fichier** — ce qui n'est
     pas le cas d'un export — donc l'option 1 est la seule conforme.
  Conséquence opérationnelle : un OS exporté n'existe que sur son worker d'origine
  jusqu'à la nuit suivante. Le placement doit soit privilégier ce worker pour les labs
  utilisant cet OS, soit accepter ce délai ; à documenter dans l'UI/admin.
- Vérifier qu'aucun autre code (`WorkerHandshakeMessageHandler`, etc.) ne déclenche de
  copie worker → worker en journée.

### 6.5 Commandes `app:files:sync` et service `app:files:sync-service`

Deux commandes Symfony s'appuient sur le même service `ReferenceFileSyncManager`
(testable sans console, algorithme du § 8.2) :

1. **`app:files:sync`** (`src/Command/SyncReferenceFilesCommand.php`) : exécution
   ponctuelle pour les tests, le diagnostic et la maintenance. Options recommandées :
   - `--dry-run` : affiche le plan (fichiers manquants par worker, source choisie) sans
     dispatcher ni supprimer ;
   - `--worker=<ip>` : limite aux workers ciblés (debug/maintenance) ;
   - `--type=image|iso|lxc` : filtre ;
   - `--no-purge` : ne purge pas les fichiers front ;
   - `--timeout=<secondes>` : timeout par copie.

   Retour : code 0 si le plan a été exécuté sans erreur bloquante ; code non nul ou
   avertissement si des fichiers sont introuvables partout ou si des workers restent en
   échec.

2. **`app:files:sync-service`** (`src/Command/SyncReferenceFilesServiceCommand.php`) :
   commande **longue durée** lancée par le service systemd
   `remotelabz-files-sync.service` (§ 8.1). Elle ne s'arrête pas après un run : elle
   planifie elle-même ses passages en **UTC** (créneaux 01:00 et 04:00, aucun run entre
   06:00 et 20:00 UTC), exécute `ReferenceFileSyncManager`, gère proprement
   `SIGTERM`/`SIGINT` et persiste l'état dans
   `/opt/remotelabz/var/files-sync/state.json` ainsi que l'historique dans
   `/opt/remotelabz/var/files-sync/history.jsonl` (affiché sur
   `/admin/reference-files`). En cas d'avertissement/erreur, une alerte e-mail est
   envoyée aux administrateurs.

Prévoir un verrou exclusif (fichier `var/lock/reference-files-sync.lock` via
`flock`/Symfony Lock) partagé par les deux commandes : si le service est en train de
synchroniser, un `app:files:sync` manuel ne doit pas lancer un second run simultané.

**Ne pas intégrer cette synchronisation dans `CronNightlyCommand`, un cron ou un timer
systemd** : le service permanent décrit au § 8.1 est l'unique planificateur et garantit
l'exécution nocturne unique quotidienne.

### 6.6 Nettoyage des fichiers orphelins du front

Ajouter dans le service ou une commande dédiée (appelable par la commande nocturne) :

- supprimer les fichiers de `public/uploads/images` et `public/uploads/iso` qui ne sont
  référencés par aucun `OperatingSystem`/`Iso` **et** aucun `reference_file` actif, après
  un TTL (ex. 24 h) ; cela nettoie les uploads abandonnés avant validation de formulaire ;
- supprimer les fichiers `.part`/temporaires abandonnés du staging front ;
- ne jamais supprimer un fichier référencé par une entité, même si sa purge
  `front_purged_at` n'est pas encore faite ;
- journaliser les volumes supprimés (octets libérés).

### 6.7 Prérequis d'upload côté front (déjà appliqués en local, à vérifier en prod)

Ces réglages conditionnent le bon fonctionnement des uploads avant même la
distribution :

- PHP (module Apache) : `upload_max_filesize = 20G`, `post_max_size = 21G`,
  `max_input_time = -1`, `max_execution_time = 3600`, `upload_tmp_dir` et
  `sys_temp_dir` dans un répertoire accessible par Apache (ex.
  `/opt/remotelabz/var/upload-tmp`, propriétaire `www-data`, mode `700`).
- `apache2.service` avec `PrivateTmp=true` masque `/var/tmp` : ne pas utiliser un
  répertoire de temporaire situé hors du namespace Apache ; placer `upload_tmp_dir` dans
  un chemin visible (comme ci-dessus) ou adapter le service.
- Apache : `LimitRequestBody 0` dans le vhost SSL versionné
  (`config/apache/200-remotelabz-ssl.conf`) et dans la configuration active en prod.
  `0` = pas de plafond, préférable à une grande valeur car Apache < 2.4.54 plafonne à
  `2147483647`. Le message prod `AH01588 ... limit of 1073741824` correspond à un
  `LimitRequestBody` à 1 GiB.
- Vérifier aussi les timeouts/proxy (HAProxy) et l'espace disque du répertoire de
  staging et de `upload-tmp`.
- Après modification : `apache2ctl configtest && systemctl reload apache2`, puis test
  d'un upload multipart > 1 GiB et contrôle des logs Apache/PHP.

### 6.8 Tests front

- Tests unitaires de `ReferenceFileManager` :
  - purge refusée sans worker `copied` ;
  - purge autorisée quand tous les workers ciblés sont `copied` ;
  - fichier conservé si un worker est en erreur ;
  - acquittement d'une ancienne `revision` ignoré ;
  - suppression propagée même si le fichier front est déjà purgé.
- Tests de `ReferenceFileSyncManager` avec inventaires `/os` simulés :
  - matrice fichiers × workers, sélection de source, worker offline, aucun worker ne
    possède le fichier, fallback front si staging présent ;
  - plan `--dry-run` sans dispatch.
- Tests de contrôleurs : création OS/ISO → entité flushée + `reference_file` créé +
  `ACTION_COPYFROMFRONT` dispatché ; suppression sans fichier local → `ACTION_DELETE*`
  dispatché.
- Tests de non-régression du handler : `STATE_FILE_COPIED`, `STATE_OS_COPIED`,
  `STATE_ISO_COPIED`, `STATE_ERROR` avec options partielles.
- Tests du command `app:files:sync` avec un bus mocké et une base de test (vérifier
  qu'aucune copie worker → worker n'est déclenchée en dehors du job nocturne).

---

## 7. Travaux côté worker (à confier à l'IA)

Le worker n'a pas de base de données : il expose son inventaire, exécute les copies et
renvoie toujours un `InstanceStateMessage` de résultat. Il ne décide pas de la
planification (c'est le front qui orchestre la nuit).

### 7.1 Endpoint `GET /os` : inventaire étendu

Fichier : `src/Controller/OSController.php`.

Réponse actuelle : `{ "IP": "...", "lxc": [...], "qemu": [...] }`.

À étendre de façon rétrocompatible :

```json
{
  "IP": "192.168.11.132",
  "lxc": ["Debian-bookworm", "..."],
  "qemu": ["noble-6b1d7a2934ac9.qcow2"],
  "iso": ["alpine-standard-3.24.4-x86-64-6af48126ca397.iso"],
  "files": {
    "images": {
      "noble-6b1d7a2934ac9.qcow2": { "size": 4294967296, "mtime": 1765000000 }
    },
    "iso": {
      "alpine-standard-3.24.4-x86-64-6af48126ca397.iso": { "size": 370000000, "mtime": 1765000000 }
    }
  }
}
```

Exigences :

- lister `iso` depuis `{projectDir}/iso/` (et non plus seulement `images/`) ;
- exclure les fichiers temporaires (`.part`, `.tmp`, cachés, répertoires) et ne jamais
  lister un fichier en cours de copie sous son nom final (voir § 7.3) ;
- `lxc` reste la liste `lxc-ls`, mais le front ne s'en sert que pour vérifier l'existence
  des noms de référence ; ne pas prétendre que tous les conteneurs sont des références ;
- tolérer un répertoire absent (retourner un tableau vide) ;
- pas de calcul de hash dans `/os` (trop coûteux sur plusieurs Go) ; taille/mtime
  suffisent pour l'inventaire courant ; le hash est vérifié au moment de la copie si
  fourni ;
- conserver les clés existantes (`IP`, `lxc`, `qemu`) pour ne pas casser
  `ConfigWorkerController` ni `ImageResolver`.

### 7.2 `copyFromFront()` : téléchargement fiable, streaming et atomique

Fichier : `src/Service/Instance/InstanceManager.php` (et helpers de téléchargement).

Pour `file_type = image` comme pour `file_type = iso` :

1. valider `filename` (basename, regex stricte, extension cohérente) et le type ;
2. si le fichier final existe déjà avec la taille attendue (et hash si fourni), renvoyer
   immédiatement succès sans retélécharger (idempotence) ;
3. télécharger vers un fichier temporaire `<filename>.part` **dans le répertoire
   destination** :
   - **ne pas utiliser `CURLOPT_RETURNTRANSFER`** pour les gros fichiers : écrire
     directement dans le flux (`CURLOPT_FILE`), comme le fait déjà `download_iso()` ;
   - supporter la reprise HTTP `Range` sur `.part` ;
   - si le serveur répond `200` alors qu'un offset `Range` était demandé, ne pas
     concaténer : tronquer le `.part` et repartir de zéro (ou échouer proprement) ;
   - vérifier le code HTTP (200/206), la taille finale et le hash si fourni ;
   - sur échec après tentatives, supprimer le `.part` (ou le conserver pour reprise si
     c'est explicitement géré) et renvoyer `STATE_ERROR` avec les options du § 5.2 ;
4. renommer atomiquement `.part` → `<filename>` seulement après vérification complète ;
5. renvoyer `STATE_FILE_COPIED` avec `file_type`, `filename`, `local_path`, `size`,
   `sha256?`, `reference_id`, `revision`, `worker_ip`, `user_id` ; toujours renvoyer un
   message même en cas d'exception (`\Throwable`).

Améliorer aussi `download_http_image()` utilisé au démarrage d'un device (URL ou
fallback front) pour éviter le chargement en mémoire et utiliser le même helper
streaming/`.part`/vérification. Pour un fichier provenant d'une URL externe, conserver
la validation SSL ; pour le front interne, conserver le comportement SSL actuel.

`download_iso()` : vérifier la taille/le hash si fournis, ne pas se contenter de
`filesystem->exists($destination)`, et appliquer les mêmes contrôles de reprise.

### 7.3 `copy2worker()` : ISO + copie QEMU/LXC fiable et idempotente

Fichier : `src/Service/Instance/InstanceManager.php`.

#### QEMU (images)

- Remplacer le chemin en dur `/opt/remotelabz-worker/images/` par
  `$this->kernel->getProjectDir() . '/images/'` (ou `install_directory`).
- Valider `os_imagename` (basename, regex, extension `.qcow2`/`.img`/`.raw` selon les
  conventions).
- Vérifier que le fichier source existe et que sa taille est cohérente avant de lancer
  `rsync` ; vérifier l'espace libre côté destination si possible.
- **Copie atomique** : ne pas écrire directement dans le nom final. Utiliser un nom
  temporaire distant (ex. `<filename>.part.<run>` ou copie puis `mv` distant) et
  renommer seulement après vérification de la taille (et hash si fourni) :
  ```text
  rsync --partial ... source worker@dest:/tmp_or_images/<filename>.part
  ssh worker@dest "mv <filename>.part <filename>"   # après contrôle taille
  ```
  Adapter si l'on souhaite conserver la reprise : le `.part` ne doit jamais apparaître
  dans `/os`.
- Limiter la concurrence (un verrou par fichier destination, ex.
  `var/run/copy2worker/<filename>.lock`) et prévoir un timeout long/adapté à la taille.
- Retourner `STATE_OS_COPIED` avec `worker_dest_ip`, `file_type=image`, `filename`,
  `reference_id`, `revision`, `size` ; sur erreur `STATE_ERROR` avec `options.state =
  copy_os` et le message d'erreur.

#### ISO

- Même mécanisme que QEMU mais répertoire `{projectDir}/iso/` et `file_type=iso`.
- Router `copy2worker()` sur `file_type` (ou `hypervisor === 'iso'`), sans casser les
  descriptors existants qui n'ont pas `file_type` :
  ```php
  $kind = strtolower($data['file_type'] ?? $data['hypervisor'] ?? '');
  ```
- Retourner `STATE_ISO_COPIED` (constante existante) avec les mêmes options que QEMU
  (`state=copy_os`, `worker_dest_ip`, `file_type=iso`, `filename`, ...).
- Vérifier taille/hash après copie et ne renommer qu'après succès.

#### LXC

- Conserver la logique existante de clone/destroy distant, mais :
  - corriger les branches d'erreur qui utilisent des variables non définies
    (`$deviceInstance`, etc.) ;
  - ne traiter que des noms de templates de référence valides (pas un UUID d'instance) ;
  - rendre l'opération idempotente : si la destination possède déjà le template, ne pas
    le détruire/recréer inutilement (sauf réparation explicite) ;
  - vérifier l'espace libre et journaliser clairement chaque étape ;
  - toujours renvoyer `STATE_OS_COPIED` ou `STATE_ERROR` avec `worker_dest_ip`,
    `file_type=image` (ou `lxc`), `filename`, `reference_id`, `revision`.
- Le format actuel (archive tar + SSH) peut être conservé ; ne pas modifier le contrat
  de nommage des conteneurs de base.

### 7.4 Suppression / renommage

- `deleteOS()` : supprimer un fichier QEMU ou un conteneur LXC de référence de façon
  idempotente (succès même si déjà absent), valider le nom, retourner
  `STATE_OS_DELETED` avec `os_imagename`, `hypervisor`, `workerIP`, `user_id` (comme
  aujourd'hui). Ne jamais toucher aux instances de lab.
- `deleteISO()` : supprimer `<filename>` et son éventuel `.part`, idempotent, retourner
  `STATE_ISO_DELETED` avec `iso_filename`, `workerIP`, `user_id` ; conserver le format
  attendu par le front.
- `renameOS()` : conserver le comportement existant ; vérifier le cas LXC (le code
  actuel semble inverser `error` sur `lxc_clone`, à auditer) et la présence du source.
- `ACTION_RENAMEISO` : ajouter le cas dans `InstanceActionMessageHandler` et une méthode
  `renameISO()` dans `InstanceManager` (fichier ISO source/destination, `.part` exclu),
  ou convenir avec le front d'utiliser suppression + recopie. Retourner
  `STATE_RENAMED`/`STATE_ERROR` de façon cohérente avec le front.
- Journaliser chaque opération avec filename, worker source/destination, durée, taille.

### 7.5 Sécurité, performance, robustesse

- Valider tous les `filename`/`os_imagename` reçus par message (basename, regex,
  longueur) : ne jamais interpoler un nom non validé dans une commande shell ; utiliser
  `escapeshellarg` partout.
- Utiliser `.part` + renommage atomique pour toute écriture de fichier de référence.
- Ne pas charger un fichier de plusieurs Go en mémoire PHP ; utiliser `curl` en flux et
  `rsync`/`scp`/`tar` en sous-processus.
- Prévoir un timeout de copie suffisant (ex. proportionnel à la taille, ou paramétrable
  via le descriptor) et un log de progression sans spammer le bus de messages.
- Vérifier l'espace disque avant copie et renvoyer une erreur explicite si insuffisant.
- Les opérations doivent être idempotentes (rejouer un message ne doit pas corrompre ni
  dupliquer un fichier).
- Ne jamais envoyer de `fail` silencieux : `InstanceActionMessageHandler` doit toujours
  produire un `InstanceStateMessage` ; vérifier que les nouveaux cas (ISO, erreurs) y
  sont couverts.

### 7.6 Tests worker

- `GET /os` : présence de `iso`, exclusion des `.part`, répertoires vides, compatibilité
  des clés existantes.
- `copyFromFront()` : téléchargement image et ISO, `.part` → nom final, taille/hash
  corrects, reprise `Range` (206), réponse 200 inattendue en reprise, fichier déjà
  présent (idempotence), nom invalide rejeté, erreur réseau → `STATE_ERROR` avec options
  complètes.
- `copy2worker()` : QEMU et ISO (chemin source/destination, `.part` non listé,
  vérification taille/hash), LXC (branch erreur sans variable non définie), fichier
  source absent, destination déjà à jour.
- `deleteOS()` / `deleteISO()` : suppression idempotente, `.part` supprimé.
- Non-régression des autres actions du handler (`create`, `start`, etc.).

---

## 8. Synchronisation nocturne

### 8.1 Service systemd permanent (sans timer ni cron)

La synchronisation est assurée par un **service systemd permanent**, et non par un cron
ou un timer :

- `bin/systemd/remotelabz-files-sync.service` :

  ```ini
  [Unit]
  Description=RemoteLabz nightly reference files synchronization service
  After=network-online.target mysql.service rabbitmq-server.service remotelabz.service
  Wants=network-online.target

  [Service]
  Type=simple
  User=www-data
  Group=www-data
  WorkingDirectory=/opt/remotelabz
  ExecStart=/usr/bin/php /opt/remotelabz/bin/console app:files:sync-service --no-interaction
  Restart=always
  RestartSec=10
  StandardOutput=journal
  StandardError=journal
  Nice=10
  PrivateTmp=yes
  NoNewPrivileges=yes

  [Install]
  WantedBy=multi-user.target
  ```

  - `Type=simple` : le processus reste actif en permanence et planifie lui-même son
    passage nocturne (pas de `.timer`, pas de fichier cron, pas de `CronNightlyCommand`).
  - `Restart=always` : en cas de crash ou de redémarrage du serveur, systemd relance le
    service ; l'état est persisté dans `/opt/remotelabz/var/files-sync/state.json` et
    l'historique dans `/opt/remotelabz/var/files-sync/history.jsonl`.
  - **Règle de planification interne (UTC)** :
    - créneaux quotidiens à **01:00** et **04:00 UTC** ; le second sert de rattrapage
      ou de nouvel essai si le premier n'a pas réussi ;
    - **aucun run entre 06:00 et 20:00 UTC**, ni entre 20:00 et 01:00 UTC : si le
      service démarre après 06:00 UTC il attend le lendemain 01:00 UTC ;
    - un run n'est marqué réussi (`last_success_date`) qu'après un code de sortie
      `EXIT_OK` ; en cas d'avertissement/erreur/verrou occupé, un nouvel essai est
      tenté au créneau suivant (04:00 UTC) si la fenêtre 01:00–06:00 UTC est encore
      ouverte ;
    - un rattrapage immédiat est effectué au démarrage dans la fenêtre 01:00–06:00 UTC
      si aucun run n'a réussi pour la date UTC du jour et qu'aucun essai n'a eu lieu
      depuis le dernier créneau passé ;
    - entre deux runs, le service dort par intervalles courts afin de réagir
      proprement à `SIGTERM`/`SIGINT` ; il journalise l'heure de prochaine exécution ;
    - en cas d'avertissement ou d'erreur, un e-mail d'alerte est envoyé aux
      administrateurs (repli sur `CONTACT_MAIL`) et le run est visible dans le journal
      de la page `/admin/reference-files`.
  - `After=... remotelabz.service` : le consumer front (`remotelabz.service`) doit tourner
    pour traiter les acquittements `InstanceStateMessage` pendant le run.
  - Durée d'un run : le service reste vivant après le run ; les timeouts par copie sont
    gérés dans `ReferenceFileSyncManager` (pas de `TimeoutStartSec` systemd court).
  - `PrivateTmp=yes` est sans risque ici car le service n'utilise pas le répertoire
    d'upload Apache.
  - Ajouter l'activation du service dans `lib/remotelabz/Installer.php` (liste
    `enableServices()` et symlink de l'unité) et le documenter dans
    `bin/systemd/README.md`. **Ne pas créer de `.timer` ni de cron.**
  - Vérification : `systemctl status remotelabz-files-sync.service`,
    `journalctl -u remotelabz-files-sync.service`.

> **Contrainte respectée** : aucun autre chemin (activation de worker, export,
> handshake) ne doit déclencher de copie worker → worker. Le service permanent est
> l'unique déclencheur périodique, une fois par nuit.

### 8.2 Algorithme de `ReferenceFileSyncManager`

1. **Verrou** : prendre un verrou exclusif non bloquant ; si déjà verrouillé, logguer et
   retourner 0.
2. **Reconciliation du catalogue** :
   - parcourir `OperatingSystem` (QEMU avec `imageFilename` non nul et `imageUrl` nul ;
     LXC avec `imageFilename` non nul hors `natif`/`Service`) et `Iso` (`filename` non
     nul, `filename_url` nul) ;
   - créer/mettre à jour `reference_file` manquants ; marquer `deleted` les références
     qui n'ont plus d'entité ;
   - ne jamais inclure les sources URL externes.
3. **Inventaire des workers** :
   - pour chaque `ConfigWorker` disponible, appeler `GET http://<ip>:<port>/os` avec un
     timeout court (ex. 5–10 s) ;
   - si échec : marquer le worker `unreachable` pour ce run (ne pas bloquer les autres) ;
   - construire pour chaque worker la présence par type : `qemu`, `iso`, `lxc`
     (pour LXC, tester l'appartenance des noms de référence à la liste `lxc`).
4. **Calcul du plan** :
   - pour chaque `reference_file` actif et chaque worker disponible :
     - si présent (et taille cohérente si l'inventaire la fournit) → vérifier/mettre à
       jour `worker_file.status = copied`, `last_verified_at` ;
     - si absent ou taille incohérente → cible de copie ;
   - choisir une source pour chaque cible :
     1. un autre worker disponible possédant le fichier (de préférence avec
        `worker_file.status = copied`, en évitant le worker cible et en répartissant les
        sources si possible) → `ACTION_COPY2WORKER_DEV` vers la queue de la source ;
     2. sinon, si le fichier existe encore dans le staging front (cas d'un upload jamais
        distribué ou d'un worker jamais disponible) → `ACTION_COPYFROMFRONT` vers la
        cible (fallback de récupération) ;
     3. sinon → marquer `missing_everywhere` et alerter (voir § 8.5), ne rien inventer.
   - ne jamais choisir un worker non joignable comme source.
5. **Exécution** :
   - traiter les copies par lots bornés (recommandation : au plus 1 copie active par
     worker source et 2 copies totales simultanées, configurable) pour ne pas saturer le
     réseau/les disques ; en cas de millions de fichiers, découper par type ;
   - avant dispatch, passer la ligne `worker_file` en `copying` avec `source` et
     `attempts++` ;
   - dispatcher `ACTION_COPY2WORKER_DEV` vers la source (ou `ACTION_COPYFROMFRONT` vers
     la cible pour le fallback front) ;
   - attendre l'acquittement (mise à jour par `InstanceStateMessageHandler`) ou un
     timeout adapté à la taille ; en cas de timeout, marquer `error` (le `.part`/rsync
     permettra une reprise au prochain run) et continuer ;
   - ne pas réessayer indéfiniment dans la même nuit : 1 tentative par cible et par run.
6. **Post-traitement** :
   - pour les `reference_file` dont le fichier front existe encore : appliquer la règle
     de purge (§ 4.3) après vérification des statuts ;
   - nettoyer les uploads orphelins du front (§ 6.6) ;
   - écrire un résumé structuré dans les logs : nombre de fichiers, copies réussies,
     échecs, workers injoignables, fichiers sans source, octets copiés, durée.
7. **Code de sortie** : `0` si tout est cohérent ; non nul/avertissement si des fichiers
   sont `missing_everywhere` ou si des copies automatiques échouent.

### 8.3 Reprise et workers indisponibles

- Un worker absent pendant la nuit est simplement ignoré ; le run suivant (la nuit
  suivante) le retrouvera dans `/os` et copiera les fichiers manquants depuis un worker
  qui les possède.
- Un worker réactivé en journée ne déclenche aucune copie immédiate (exigence
  nocturne) : il attend le prochain passage nocturne. Si un lab doit démarrer sur ce
  worker avant, le front peut le refuser ou le placer sur un worker possédant déjà
  l'image (voir cas limites § 9).
- Les copies interrompues (timeout, coupure réseau) laissent un `.part` non listé par
  `/os` ; la nuit suivante, la source renvoie le fichier complet (rsync peut reprendre
  avec `--partial`) et la destination renomme seulement après vérification.
- Un fichier nouveau dont la distribution initiale a échoué pour tous les workers reste
  dans le staging front ; la nuit suivante, le plan le détecte (aucun worker ne le
  possède) et utilise le fallback `ACTION_COPYFROMFRONT` ; une fois au moins un worker
  copié, la purge devient possible.

### 8.4 Concurrence, verrous et temps

- Verrou global de commande (empêche deux runs).
- Verrou par fichier/destination dans `copy2worker()` pour éviter deux copies
  concurrentes du même fichier.
- Limiter le parallélisme côté front ; côté worker, `rsync` peut être lancé avec
  `nice`/`ionice` et éventuellement un `--bwlimit` configurable pour préserver la
  latence des labs la nuit.
- Prévoir un timeout par copie proportionnel à la taille (ex. base + taille / débit
  minimal) ; le service permanent ne doit pas dépendre d'un `TimeoutStartSec` systemd
  pour borner un run, qui peut être long pour de gros volumes.
- Journaliser la progression (début/fin par fichier) sans envoyer de `InstanceStateMessage`
  intermédiaire (le contrat ne prévoit que le résultat final).

### 8.5 Rapport et alertes

- Erreur critique si un `reference_file` actif n'existe sur **aucun** worker et n'est
  pas disponible sur le front (perte de données) : log `critical` + notification aux
  administrateurs (via le service de notification existant ou e-mail admin).
- Avertissement si un worker est injoignable ou si une copie échoue de façon répétée
  (ex. `attempts >= 3`).
- Résumé exploitable pour l'exploitation : nombre de workers, fichiers par type,
  fichiers manquants avant/après, copies dispatchées/réussies/échouées, volume, durée.
- `--dry-run` doit produire le même plan sans modifier la base, sans dispatcher et sans
  supprimer de fichier.

---

## 9. Cas limites et gestion des erreurs

| Cas | Comportement attendu |
|---|---|
| Upload alors qu'aucun worker n'est disponible | Fichier conservé sur le front ; catalogue `staged` ; le job nocturne/prochain passage fera front → worker dès qu'un worker répond ; pas de purge sans copie confirmée |
| Worker hors ligne au moment de l'upload | Non ciblé ; `worker_file` en `pending`/absent ; rattrapage par la synchro nocturne worker → worker |
| Copie front → worker en échec (timeout, disque plein, réseau) | `worker_file.status = error`, `last_error` renseigné ; fichier front conservé ; retry au job nocturne (via un autre worker ou front) |
| Fichier supprimé du front après purge mais worker manquant | La synchro nocturne copie depuis un worker qui possède le fichier ; si aucun worker ne l'a, alerte critique |
| Nouveau worker ajouté | Aucune copie immédiate ; ses fichiers manquants apparaissent au prochain `GET /os` nocturne et sont copiés depuis les autres workers |
| Remplacement d'un fichier (même entité) | Nouveau `filename` + nouvelle `revision` ; ancien fichier supprimé sur tous les workers même si purgé du front ; acquittements de l'ancienne révision ignorés |
| Suppression d'une entité | `ACTION_DELETEOS`/`ACTION_DELETEISO` envoyés à tous les workers à partir du `filename` en base, indépendamment de la présence du fichier front |
| Export d'un OS (worker → worker) | Pas de copie immédiate en journée ; l'OS reste sur son worker d'origine jusqu'à la nuit suivante ; le placement doit en tenir compte ou accepter le délai |
| Worker réponde `STATE_ERROR` après un `ACTION_COPY*` | Le front met à jour la ligne `worker_file` en `error` et continue les autres copies ; pas de blocage du run |
| Message AMQP obsolète (fichier remplacé/supprimé entre-temps) | Le front compare `revision` (et l'existence de la référence) et ignore l'acquittement ; ne jamais supprimer un fichier par nom sans vérifier la révision |
| LXC de base absent de tous les workers | Rien à copier ; le worker continue à le créer à la demande au démarrage d'un device, ou un admin peut le provisionner ; une fois présent sur un worker, la nuit suivante le réplique |
| `lxc-ls` contient aussi des instances de lab | Le job ne compare que les noms de référence du catalogue ; ne jamais copier/supprimer un conteneur dont le nom n'est pas dans le catalogue |
| Disque worker insuffisant | Le worker refuse la copie avec `STATE_ERROR` explicite ; le front conserve l'état `error` et alerte ; ne pas supprimer le fichier source |
| Nom de fichier suspect (`../`, `/`, caractères shell) | Rejeté côté front à l'upload/registration et côté worker dans chaque handler/copy ; aucun accès hors des répertoires dédiés |
| Run nocturne interrompu (reboot) | Le service systemd redémarre (`Restart=always`) et rattrape le run s'il est encore dans la fenêtre nocturne et que le run du jour n'a pas été enregistré ; les `.part` ne sont pas listés ; le run suivant recalcule l'inventaire et reprend |
| Deux runs simultanés | Verrou global : le second s'arrête sans effet |

---

## 10. Plan de déploiement et vérifications

### 10.1 Ordre recommandé

1. **Workers** : déployer les évolutions `/os` (ISO), `copyFromFront()` streaming/atomique,
   `copy2worker()` ISO + copie atomique, suppression/renommage idempotents. Redémarrer
   les consumers `remotelabz-worker` sur chaque worker.
2. **Front** : appliquer la migration Doctrine (`reference_file`, `worker_file`), déployer
   le service de catalogue/distribution, les modifications controllers/handler,
   désactiver les déclenchements worker → worker hors nuit, ajouter les commandes
   `app:files:sync` et `app:files:sync-service`, ainsi que le service systemd.
3. **Systemd** : copier/symlinker uniquement `remotelabz-files-sync.service` (sans
   `.timer` ni cron), `systemctl daemon-reload`,
   `systemctl enable --now remotelabz-files-sync.service`.
4. **Configuration upload prod** : vérifier/appliquer PHP, Apache
   (`LimitRequestBody 0`), `PrivateTmp`/`upload_tmp_dir`, HAProxy, puis redémarrer/recharger.
5. **Vérification manuelle** : lancer `app:files:sync --dry-run` puis un run réel.
6. **Nettoyage** : les fichiers front déjà distribués doivent être purgés par la nouvelle
   logique ; vérifier l'espace libéré. Ne supprimer manuellement aucun fichier sans
   vérifier qu'au moins un worker le possède.

### 10.2 Vérifications

- `GET http://<worker>:<port>/os` contient `iso`, `qemu`, `lxc` et `files`.
- Upload d'un petit ISO/image de test : l'entité est créée, `ACTION_COPYFROMFRONT` est
  journalisé, les workers reçoivent `STATE_FILE_COPIED`, `worker_file` passe `copied`,
  puis le fichier disparaît de `public/uploads/...` et `front_purged_at` est renseigné.
- Suppression de l'entité après purge : les workers reçoivent `ACTION_DELETE*` et le
  fichier disparaît de leur disque.
- Arrêt d'un worker pendant un upload : le front ne bloque pas indéfiniment ; le worker
  est rattrapé au prochain run nocturne (vérifier `/os` avant/après).
- `app:files:sync --dry-run` : plan cohérent, aucune modification.
- `systemctl status remotelabz-files-sync.service` : service `active (running)`, et
  journal indiquant le prochain créneau (01:00 ou 04:00 UTC, aucun run entre 06:00 et
  20:00 UTC) ; aucun `.timer` ni cron associé.
- Journaux : aucune copie worker → worker en dehors du service de synchronisation
  nocturne (journaux `InstanceManager:copy2worker`), et aucune erreur `STATE_ERROR`
  silencieuse.
- Espace disque front : `df -h`, `du -sh public/uploads/images public/uploads/iso` avant/après.

### 10.3 Rollback

- Désactiver le service (`systemctl disable --now remotelabz-files-sync.service`) suffit
  à arrêter la réplication nocturne.
- Les évolutions des workers sont rétrocompatibles (champs optionnels, `file_type`
  facultatif) ; un front non déployé continue de fonctionner avec les anciens messages.
- Conserver la possibilité de désactiver la purge automatique (`--no-purge` ou paramètre
  de configuration) pendant la période de rodage, tout en gardant la distribution et le
  suivi ; ne jamais supprimer les fichiers front tant que la vérification n'est pas
  validée.

---

## 11. Découpage des tâches et critères d'acceptation

### 11.1 Front

- [ ] Entités/migration `reference_file` + `worker_file` avec contraintes et index.
- [ ] Service `ReferenceFileManager` : enregistrement, distribution initiale, acquittements,
      purge conditionnelle, suppression propagée, nettoyage des orphelins.
- [ ] Controllers OS/ISO : flush avant dispatch, plus de suppression locale non suivie,
      suppression/remplacement propagés même après purge.
- [ ] `InstanceStateMessageHandler` : suivi `STATE_FILE_COPIED`, `STATE_OS_COPIED`,
      `STATE_ISO_COPIED`, `STATE_ERROR`, `STATE_OS_DELETED`, `STATE_ISO_DELETED` ;
      notifications adaptées ; gestion `revision`.
- [ ] Désactivation des copies worker → worker hors nuit (`ConfigWorkerController`,
      `Sync2OS`) ; aucun autre chemin ne les déclenche.
- [ ] Commandes `app:files:sync` (ponctuelle/dry-run) et `app:files:sync-service`
      (service longue durée avec planification interne, état `state.json`/`history.jsonl`, signaux,
      verrou) + unité systemd `remotelabz-files-sync.service` (`Type=simple`,
      `Restart=always`) + intégration Installer/README. **Aucun timer ni cron.**
- [ ] Rapprochement du catalogue et inventaire `/os` intégré au service de synchro.
- [ ] Tests listés au § 6.8 passants.

**Critères d'acceptation front** : un upload n'occupe plus durablement le front ; aucun
fichier supprimé sans worker confirmé ; une suppression d'entité fonctionne même après
purge ; aucune copie worker → worker n'est dispatchée hors du service nocturne ; la
synchronisation est assurée par un service systemd permanent une fois par nuit, de
façon idempotente.

### 11.2 Worker (à transmettre à l'IA)

- [ ] `/os` expose `iso` et `files` (tailles), sans `.part`, en conservant `IP/lxc/qemu`.
- [ ] `copyFromFront()` gère image et ISO en streaming, `.part`/reprise `Range`/HTTP 200
      en reprise, vérification taille/hash, renommage atomique, idempotence, réponses
      `STATE_FILE_COPIED`/`STATE_ERROR` enrichies.
- [ ] `download_http_image()` / `download_iso()` ne chargent plus les fichiers en
      mémoire et vérifient taille/hash.
- [ ] `copy2worker()` gère QEMU, LXC et ISO, avec chemins non codés en dur, validation
      des noms, copie atomique par `.part`/`mv`, vérification taille/hash, verrou et
      timeouts ; retourne `STATE_OS_COPIED`/`STATE_ISO_COPIED`/`STATE_ERROR` avec les
      options convenues.
- [ ] `deleteOS()`/`deleteISO()` idempotents ; `renameOS()`/`renameISO()` fiables ;
      branches d'erreur LXC corrigées.
- [ ] Aucun fallback silencieux ; toutes les erreurs renvoient un `InstanceStateMessage`.
- [ ] Tests listés au § 7.6 passants et non-régression des actions existantes.

---

## Annexe A — Messages à réutiliser (récapitulatif contractuel)

| Action / état existant | Sens | Usage dans la stratégie |
|---|---|---|
| `InstanceActionMessage::ACTION_COPYFROMFRONT` | Front → worker | Distribution initiale image/ISO ; fallback front d'un fichier non encore purgé |
| `InstanceStateMessage::STATE_FILE_COPIED` | Worker → front | Acquittement copie front → worker (image ou ISO) |
| `InstanceActionMessage::ACTION_COPY2WORKER_DEV` | Worker source ← front | Copie worker → worker QEMU/LXC/ISO (uniquement via le service nocturne `app:files:sync-service`) |
| `InstanceStateMessage::STATE_OS_COPIED` | Worker → front | Acquittement copie worker → worker QEMU/LXC |
| `InstanceStateMessage::STATE_ISO_COPIED` | Worker → front | Acquittement copie worker → worker ISO |
| `InstanceActionMessage::ACTION_DELETEOS` | Front → worker | Suppression image QEMU/LXC (même après purge front) |
| `InstanceStateMessage::STATE_OS_DELETED` | Worker → front | Acquittement suppression OS |
| `InstanceActionMessage::ACTION_DELETEISO` | Front → worker | Suppression ISO (même après purge front) |
| `InstanceStateMessage::STATE_ISO_DELETED` | Worker → front | Acquittement suppression ISO |
| `InstanceActionMessage::ACTION_RENAMEOS` | Front → worker | Renommage image OS |
| `InstanceActionMessage::ACTION_RENAMEISO` | Front → worker | Renommage ISO (à implémenter côté worker) |
| `InstanceStateMessage::STATE_ERROR` | Worker → front | Échec de toute copie/suppression/renommage, avec `options.state` |

Aucun ajout de classe dans `lib/remotelabz-message-bundle` n'est requis.

---

## Annexe B — Commandes utiles

```bash
# Vérifier l'inventaire d'un worker
curl -sS http://<worker-ip>:<port>/os | jq .

# Lancer le plan de synchronisation sans effet
php /opt/remotelabz/bin/console app:files:sync --dry-run --no-interaction

# Lancer la synchronisation réelle ponctuellement (test/maintenance)
sudo -u www-data php /opt/remotelabz/bin/console app:files:sync --no-interaction

# Vérifier le service permanent et les logs (aucun timer/cron associé)
systemctl status remotelabz-files-sync.service
journalctl -u remotelabz-files-sync.service --since yesterday

# Suivre les acquittements et copies côté front
tail -f /opt/remotelabz/var/log/prod.log | grep -E "ReferenceFile|copyfromfront|copy_os|files:sync"

# Vérifier la présence physique sur un worker
ls -lh /opt/remotelabz-worker/images /opt/remotelabz-worker/iso
sudo lxc-ls -1

# Contrôle uploads / limites Apache en prod
apache2ctl -M | grep -i php
apache2ctl configtest
grep -R "LimitRequestBody" /etc/apache2/
php -i | grep -E "upload_max_filesize|post_max_size|upload_tmp_dir|max_execution_time"
```
