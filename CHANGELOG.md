# Changelog

## 1.9.1

- Les données sensibles que d'autres extensions rangent sur les commandes et les clients ne quittent plus la boutique : IBAN et coordonnées bancaires, chiffres de carte, pièces d'identité, mots de passe, jetons d'accès, codes de carte cadeau, adresses IP enregistrées par ces extensions. Le tri porte sur le nom du champ, puis sur le contenu (JSON et valeurs sérialisées compris).
- Un IBAN (longueur du pays et clé de contrôle) ou un numéro de carte (clé de Luhn) écrit dans une note, une adresse ou un champ libre est masqué ou retiré.
- Produits, catégories et codes promo : seuls les secrets techniques sont retirés, les caractéristiques ne changent pas.

## 1.9.0

- Collecte par la boutique : quand Cloudflare ou un pare-feu bloque les appels de Fullmetrix, la boutique demande à Fullmetrix ce qu'il attend (`collect/claim`), l'exécute et dépose le résultat (`collect/push`). Appels signés (signature v2), réponse vérifiée avec le nonce envoyé, TLS vérifié, aucune redirection suivie.
- Nouveau groupe de cron `fullmetrix_collect`, dans son propre processus, chaque minute : il sort aussitôt si rien n'est dû et travaille 50 s au plus. Après une connexion ou une mise à jour, il demande tout de suite puis chaque minute pendant 15 minutes. Trois passages de suite en échec : pause de 5 minutes, séparée des webhooks.
- Commande `bin/magento fullmetrix:collect:run` pour lancer un passage à la main. Si la zone Magento est déjà posée hors crontab, elle refuse de collecter (code de sortie 1) plutôt que d'envoyer des prix sans règles catalogue.
- La demande de renvoi de tous les produits est maintenant datée. En collecte, l'accusé ne l'efface que si elle date d'avant le début de la collecte ; l'accusé direct garde son comportement.
- Le back-office affiche la synchro en cours et la dernière synchro aussi pour une collecte.
- Liste fermée : comptes, pages de flux, commandes récentes, et l'accusé de rafraîchissement des produits. Aucune autre commande, aucune création de coupon.
- Les pages sont coupées entre deux lignes, avec un curseur qui avance même sur une ligne illisible. Une erreur renvoie 500, jamais une page déclarée complète.
- Même contexte que l'export direct : boutique configurée et sa langue, adresses des médias et des produits en https quand la boutique en a, règles de prix catalogue appliquées au prix final (Magento ne les active que sur la vitrine, le module les active seulement pendant la collecte). Sans `Magento_CatalogRule`, rien ne casse.
- Le flux direct (`/fullmetrix/api/stream`) renvoie exactement les mêmes octets et les mêmes en-têtes. Son moteur est maintenant dans `StreamExporter`.
- Déconnexion : l'état de la collecte est effacé.
- Après la mise à jour, lancer `setup:upgrade`, `setup:di:compile`, `setup:static-content:deploy` (avec les langues de la boutique), `cron:run --group=fullmetrix`, `cron:run --group=fullmetrix_collect` puis `cache:flush`. Un hébergeur qui liste les groupes de cron à la main doit ajouter `fullmetrix_collect`.

## 1.8.3

- Produit groupé (bundle) : `unit_cost` est la somme de `base_cost` x quantité de chaque enfant, ramenée à une unité du parent. Si un enfant n'a pas de coût, `null` plutôt qu'un coût sous-estimé.
- Aucune requête ajoutée : les enfants sont déjà chargés avec la commande.
- Après la mise à jour, lancer `setup:upgrade`, `setup:di:compile`, `setup:static-content:deploy` (avec les langues de la boutique), `cron:run --group=fullmetrix` puis `cache:flush`.

## 1.8.2

- Avoir Amasty Store Credit : quand les colonnes `amstorecredit_amount` existent, la commande et l'avoir envoient `store_credit_amount` et `base_store_credit_amount`. Sans Amasty, rien n'est ajouté. La valeur vient de la ligne déjà chargée, sans requête.
- L'avoir envoie le port remboursé hors taxe et sa taxe dans `shipping_lines` (`total`, `total_tax`), le format déjà lu pour les remboursements WooCommerce.
- Chaque ligne de commande envoie son coût d'achat unitaire hors taxe dans la devise de la commande (`unit_cost`), lu dans `base_cost` de la ligne ou de l'enfant d'un produit configurable. Un coût absent ou à 0 est envoyé `null`.
- Après la mise à jour, lancer `setup:upgrade`, `setup:di:compile`, `setup:static-content:deploy` (avec les langues de la boutique), `cron:run --group=fullmetrix` puis `cache:flush`.

## 1.8.1

- Le module fonctionne quand Magento Inventory (MSI) est désactivé ou retiré par composer. Avant, toutes les routes de synchronisation répondaient 500 (`Cannot instantiate interface Magento\InventorySalesApi\Api\StockResolverInterface`) parce que les services MSI étaient injectés dès la construction des contrôleurs.
- Les services MSI sont chargés à l'usage par `MsiStock`, seulement si `Magento_InventorySalesApi` et `Magento_InventorySales` sont actifs et présents. Sinon, le stock vient du stock classique (`CatalogInventory`), comme le repli existant.
- MSI n'est plus requis par `composer.json` ni `module.xml` : Magento accepte de désactiver MSI avec le module installé.
- Si Magento ne parvient pas à construire un service MSI, le module passe au stock classique pour le reste de la requête au lieu de réessayer pour chaque produit.
- Sans MSI, les ventes, annulations et remises en stock d'un remboursement mettent en file les produits concernés (`LegacyStockManagementPlugin` sur `StockManagementInterface`, une seule insertion), pour que le stock vu par Fullmetrix suive le stock classique. Avec MSI, ce plugin ne fait rien : les plugins MSI existants couvrent déjà ces cas.

## 1.8.0

- Balise de mesure neutre : `id="kvo"`, clé opaque `data-kvo` (reçue du paquet, validée `^[A-Z2-7]{20}$`, sinon le code de connexion), `data-kvo-p="mg"`, `data-kvo-v`, `data-kvo-k` (chemin du point cookie) et, seulement si l'origine des envois n'est pas `fullmetrix.com`, `data-kvo-o`. Les attributs d'exclusion des extensions de cache (`data-no-optimize`, `data-no-defer`, `data-no-minify`, `data-cfasync`, `nowprocket`, `data-noptimize`, `data-ao-skip`, `data-pagespeed-no-defer`, `data-wpfc-render`) sont posés en dur ; plus aucun attribut ne vient du paquet.
- Le repli est construit par le module, sans attribut `type` : `https://fullmetrix.com/assets/js/s.js?k=<clé>`. Sans fichier local, la balise charge cette adresse.
- Le fichier est servi depuis `pub/media/kvo/<version>.js` ; `pub/media/fullmetrix/` des versions précédentes reste jusqu'à la désinstallation, qui supprime les deux.
- L'origine des envois publiée par Fullmetrix n'est acceptée que si c'est exactement `https://fullmetrix.com` ou `https://<label>.<domaine de la boutique>` (hôte de l'adresse de base, sans `www.`). Un collecteur de politique de sécurité (`Magento_Csp`, désormais requis par `composer.json` et `module.xml`) ajoute cet hôte en `script-src` et `connect-src` ; `fullmetrix.com` reste dans `csp_whitelist.xml`.
- Point cookie `POST /kvo/k` (l'ancien `/fullmetrix/keep` répond encore) : lit `_kvo_v` puis `fm_vid`, 409 seulement si un même nom est envoyé deux fois, repose `_kvo_v` et, si `fm_vid` portait la même valeur, `fm_vid` aussi : deux lignes `Set-Cookie` possibles. Répond `X-Kvo-K: 1` et `X-Fm-Keeper: 1`, toujours avant l'aire et sans session.
- La page de succès expose la commande par `data-kvo-order` (JSON `id`, `number`, `total`, `currency`) sur `<div id="kvo-o">`.
- Retirés : l'envoi du consentement newsletter (`SubscriberSaveAfter`, vérification d'abonnement à la commande, file `consent`), les événements panier serveur (`CartAddProduct`, `CartSaveAfter`). L'identification à la connexion et à la commande reste. Les lignes `consent` encore en file sont supprimées sans envoi.
- `curl_close()` n'est appelé qu'avant PHP 8.0.
- Service tiers et cookies : la boutique charge le script de mesure de Fullmetrix (politique de confidentialité `https://fullmetrix.com/privacy`). Cookies posés sur le domaine de la boutique : `_kvo_v` (visiteur, 390 jours au plus), `_kvo_s` (session, 30 min), `_kvo_c` (contact après connexion ou commande) ; les anciens `fm_*` des visiteurs déjà connus restent jusqu'à leur expiration. Le consentement de suivi n'est pas géré par le module : la commande publique `fm('consent', {...})` est appelée par le gestionnaire de balises du marchand.
- Après la mise à jour, lancer `setup:upgrade`, `setup:di:compile`, `setup:static-content:deploy` (avec les langues de la boutique), `cron:run --group=fullmetrix` puis `cache:flush`. En mode production, `setup:upgrade` vide `pub/static` : sans `setup:static-content:deploy`, la boutique répond 500. Sans le passage de cron avant `cache:flush`, les pages servent la balise distante avec le code de connexion jusqu'au prochain passage (10 min au plus) ; la pause du téléchargement héritée de la 1.7 est remise à zéro par le changement de version.
- Le collecteur de politique de sécurité lit seulement les réglages du module déjà chargés pour la page (table `flag`, cache 60 s), sans aucun appel réseau.

## 1.7.0

- Le script de suivi est servi depuis la boutique : toutes les 10 minutes, la tâche planifiée `fullmetrix_sync_tracker_script` (groupe `fullmetrix`) télécharge le script choisi par Fullmetrix en 3 s au plus, vérifie son empreinte et son origine, puis l'écrit dans `pub/media/fullmetrix/fm-<version>.js` par un fichier temporaire renommé. La balise pointe alors vers ce fichier, avec `data-platform="magento"` et `data-fm-origin`. Les envois partent toujours vers Fullmetrix.
- Sans fichier local valide, dossier non inscriptible ou après l'interrupteur à distance de Fullmetrix, la balise reste l'adresse distante d'avant, à l'identique. Si le fichier local ne se charge pas, la page recharge l'adresse distante.
- Après un échec, la tâche attend 15 minutes, puis de plus en plus longtemps jusqu'à 6 heures, et reprend seule au premier succès.
- Une version remplacée n'est supprimée qu'après 7 jours et quand le cache de page ne peut plus la servir. La version courante et la précédente restent toujours.
- La politique de sécurité du checkout de Magento 2.4.7 et plus autorise désormais `fullmetrix.com` et `app.fullmetrix.com` en `script-src` et `connect-src` : le suivi n'est plus bloqué au paiement.
- La page de succès expose la commande au script (`data-fm-order-id`, numéro, montant et devise), lue dans la session déjà chargée par Magento, sans aucun appel réseau.
- Le cookie visiteur `fm_vid` est reposé par le serveur de la boutique pour tenir sur Safari : `POST /fullmetrix/keep` répond 204 dès le lancement de Magento, avant l'aire, le contrôleur frontal et la session, sans aucun autre cookie, et réécrit `fm_vid` avec la même valeur (`Path=/`, `SameSite=Lax`, `Secure` en HTTPS, sans `Domain`). La valeur est lue dans le cookie, doit être un UUID v4 égal au corps, unique, et `Sec-Fetch-Site` doit être absent ou `same-origin`. Toute autre requête passe sans changement.
- La balise porte `data-fm-keeper` quand Fullmetrix active ce point (actif par défaut). Fullmetrix peut le couper, régler la durée du cookie (1 à 390 jours, 390 par défaut) et ajouter des attributs de consentement sur la balise (`type`, `data-cookieconsent`, `data-category`, `data-cookiescript`, `data-cmp-ab`). Point coupé : réponse 404 sans cookie.
- La désinstallation supprime `pub/media/fullmetrix/`. Après la mise à jour, lancer `setup:upgrade`, `setup:di:compile`, `setup:static-content:deploy` (avec les langues de la boutique) puis `cache:flush`. En mode production, `setup:upgrade` vide `pub/static` : sans `setup:static-content:deploy`, la boutique répond 500.

## 1.6.1

- Le statut de stock d'un produit configurable vient du stock affecté au site, comme la vente dans Magento. Il ne retombe plus sur l'ancien indicateur du produit parent quand sa quantité vendable n'existe pas.

## 1.6.0

- Les appels de Fullmetrix sont signés en v2 : méthode, query exacte, horodatage, nonce, empreinte du corps et opération visée (`fm_op`). Un paramètre pris dans le chemin au lieu de la query signée est refusé. Une commande ne peut pas être rejouée : son nonce est gardé parmi les 64 derniers.
- L'ancienne signature v1 est refusée. Elle ne se réactive qu'en secours, depuis le serveur, par `bin/magento config:set fullmetrix/security/signature_v1 1`.
- Les réponses JSON à Fullmetrix sont signées.
- Une requête d'export qui échoue trois fois de suite arrête le flux par une ligne `fatal`, sans marqueur de fin. Un échec passager reprend après la dernière ligne envoyée.
- La liste des identifiants mis à jour est triée par identifiant : une commande modifiée pendant le parcours n'est plus sautée.
- Les tables tierces liées sont lues par jointure, filtrées par identifiant et dans un ordre stable. Leur liste de colonnes n'est plus tronquée.
- Les commandes `coupon.update` et `coupon.delete` disparaissent. `coupon.create` refuse un code invalide, un montant négatif ou non numérique et une limite d'usage inférieure à 1.
- Après la mise à jour, lancer `setup:upgrade`, `setup:di:compile` et `cache:flush`.

## 1.5.1

- Same code as 1.5.0, republished under a new version number.

## 1.5.0

- The module no longer works during shoppers' requests. Checkout, cart, login, imports and stock updates only record the identifier of what changed, and the Magento cron sends everything to Fullmetrix every minute.
- Queue rows written during a database transaction are written after the commit, never inside it, so a Fullmetrix row can neither slow down nor break a checkout, a save or an import.
- No module error can interrupt an order or a save, and storefront pages never contact Fullmetrix.
- The cron job runs in its own `fullmetrix` group, in a separate process, and never delays the other Magento jobs. A crontab that only runs explicit groups must add `bin/magento cron:run --group=fullmetrix`.
- A refused row no longer blocks the others, tracking is sent even while Fullmetrix refuses store data, and catalog changes always get a share of each run.
- Cart images sent with tracking events are the storefront thumbnails again.
- Once an hour, the queue purges tracking unchanged for 24 hours, rows unchanged for 7 days and rows Fullmetrix refused 30 times, in small batches that never hold up a storefront write. Consents and deletions are never purged for their refusals, only after 7 days without change. A network outage or an unreachable Fullmetrix API (timeout, HTTP 429, 502, 503, 504, Cloudflare 520 to 527 and 530) only delays rows by a minute and never counts toward the 30 refusals. An HTTP 500 counts as a refusal of that row alone and never holds up the rows behind it.

### Upgrading and rolling back

- In production mode, run `setup:upgrade`, `setup:di:compile` and `cache:flush` for the upgrade, and the same sequence for a rollback. Without `setup:di:compile`, the checkout fails right after payment.
- Before rolling back to 1.4, empty the queue: wait until `bin/magento fullmetrix:status` shows `Queue: 0 pending`. 1.4 cannot read the rows 1.5 writes and would drop them.
- PHP 8.1 or later is required. Do not copy the module onto a store still running PHP 7.4.
