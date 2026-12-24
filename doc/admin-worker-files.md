# Administration de la synchronisation des images worker

## Objectif

Donner aux administrateurs et super administrateurs une vue de l'état des images
QEMU, templates LXC et ISO sur chaque worker, des fichiers image/ISO encore
présents dans le staging du front, et permettre une copie manuelle ciblée en cas
de désynchronisation.

## Modifications de code

1. **Réutiliser le catalogue et les acquittements** : `reference_file` identifie
   chaque fichier/version et `worker_file` conserve le résultat de copie, la date
   de vérification, les tentatives et l'erreur éventuelle. Aucun nouveau stockage
   ni format de message n'est introduit.
2. **Exposer l'inventaire worker** : rendre accessible la lecture de l'endpoint
   worker existant `GET /os` depuis le service de synchronisation. Une réponse
   valide affiche la présence actuelle; un worker injoignable ou une catégorie
   d'inventaire manquante affiche un état inconnu. Les workers désactivés sont
   identifiés séparément. La présence front est vérifiée dans les répertoires de
   staging configurés.
3. **Créer la page `/admin/reference-files`** : ajouter un contrôleur et un template
   listant les OS QEMU/LXC et les ISO file-backed déclarés en base, avec un état
   par worker et sur le front. Exclure les sources externes et les OS réservés
   `natif`/`service`. Créer l'entrée de catalogue manquante à la consultation pour
   permettre son suivi. Rendre chaque filename cliquable vers la page détail de
   l'OS ou de l'ISO correspondant. Ajouter les liens depuis `/admin` et le menu
   latéral System.
4. **Ajouter une action manuelle sécurisée** : un formulaire POST protégé par CSRF
   demande la copie d'un fichier manquant vers un worker disponible. Choisir comme
   source un worker joignable qui possède l'image, ou le fichier du front en dernier
   recours. Réutiliser les messages de copie existants, mettre `worker_file` à jour
   et exposer toute erreur de dispatch. Cette action est une demande explicite
   d'administrateur en complément de la synchronisation nocturne.
5. **Afficher le résultat** : indiquer que la copie est en attente d'acquittement;
   le statut et l'erreur éventuelle viennent ensuite des acquittements worker
   stockés dans `worker_file`. Le rechargement relit l'inventaire live et ne dépend
   pas du prochain passage nocturne.

Aucune migration de base de données ni nouveau contrat de message n'est requis :
les entités `ReferenceFile` et `WorkerFile` ainsi que le protocole de copie sont
déjà présents.

## Vérifications conseillées après déploiement

- Se connecter avec un compte administrateur puis ouvrir `/admin` et « OS and ISO
  sync ».
- Vérifier qu'une image absente du worker cible peut être copiée depuis un autre
  worker ou depuis le staging front.
- Vérifier qu'un worker désactivé ou injoignable n'est pas proposé comme cible.
- Après l'acquittement, recharger la page et vérifier l'état « Present » ainsi que
  la date de dernière vérification.
- Vérifier qu'une erreur AMQP ou un échec worker apparaît dans `worker_file` et
  dans le tableau, et que les rôles non administrateurs n'accèdent ni à la page ni
  à l'action de copie.
