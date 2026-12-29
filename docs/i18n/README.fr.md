# erikwang2013/etcd

<p align="center">
  <a href="../../README.md">简体中文</a> ·
  <a href="README.en.md">English</a> ·
  <a href="README.ko.md">한국어</a> ·
  <a href="README.ru.md">Русский</a> ·
  <a href="README.de.md">Deutsch</a> ·
  <a href="README.fr.md">Français</a> ·
  <a href="README.es.md">Español</a> ·
  <a href="README.pt.md">Português</a> ·
  <a href="README.hi.md">हिन्दी</a> ·
  <a href="README.ar.md">العربية</a> ·
  <a href="README.bn.md">বাংলা</a> ·
  <a href="README.id.md">Bahasa Indonesia</a> ·
  <a href="README.ja.md">日本語</a>
</p>

<p align="center">
  <img src="../pet.svg" alt="Etchy, la mascotte du projet" width="200" />
</p>

<p align="center">
  <b>Etchy</b> · un petit éléphant avec un cluster Raft à trois nœuds sur la tête et <code>k/v</code> et <code>rev</code> au bout de la trompe —<br/>
  il garde vos configurations et vos leases : coupé, il se reconnecte ; expiré, il nettoie tout seul.
</p>

Client PHP pour etcd v3 — transport double (HTTP complet / gRPC pour les RPC unaires), couvre toute l'API etcd v3 (KV / Watch / Lease / Auth / Cluster / Maintenance / Election / Lock), prêt à l'emploi avec **Laravel / Hyperf / ThinkPHP / Webman / Yii2 / Yii3**.

## Prérequis

- PHP >= 8.0 (testé sur PHP 8.5/8.6)
- serveur etcd v3.x
- Un seul chemin HTTP suffit : ext-curl, le wrapper de flux de PHP (allow_url_fopen) ou votre propre client PSR-18 — choisi automatiquement, avec une erreur claire si aucun n'est disponible

## Installation

```bash
composer require erikwang2013/etcd
```

### PHP natif (sans framework)

Ni framework, ni implémentation PSR-18, ni ext-curl — si ext-curl est chargé il est utilisé, sinon le client bascule automatiquement sur le wrapper de flux de PHP.

```php
<?php
require __DIR__ . '/vendor/autoload.php';   // votre autoload

use Erikwang2013\Etcd\EtcdClient;

$etcd = new EtcdClient(['endpoints' => ['127.0.0.1:2379']]);

$etcd->kv()->put('/app/config', '{"debug":true}');
echo $etcd->kv()->getOrFail('/app/config')['value'], "\n";

// le chemin réellement utilisé : curl / stream / none
var_dump(Erikwang2013\Etcd\Transport\HttpTransport::detectDriver());
```

Forcez un chemin avec `'driver' => 'stream'` (par défaut `auto`). Si aucun des trois n'est disponible, la requête lève une `ConnectionException` interceptable qui indique quoi activer.

## Démarrage rapide

```php
use Erikwang2013\Etcd\EtcdClient;

$etcd = new EtcdClient(['endpoints' => ['127.0.0.1:2379']]);

// écriture
$etcd->kv()->put('/app/config', '{"debug":true}');

// lecture
$result = $etcd->kv()->get('/app/config');
print_r($result['kvs'][0]);  // ['key' => '/app/config', 'value' => '{"debug":true}', ...]

// lève une exception si absent
$kv = $etcd->kv()->getOrFail('/app/config');

// balayage par préfixe
$all = $etcd->kv()->getByPrefix('/app/');
echo "total {$all['count']} entrées\n";

// suppression
$etcd->kv()->delete('/app/config');
$etcd->kv()->deleteByPrefix('/cache/');

// écriture avec bail (supprimé automatiquement après 60 s)
$lease = $etcd->lease()->grant(60);
$etcd->kv()->put('/session/123', 'active', ['lease' => $lease['ID']]);

// renouvellement
$etcd->lease()->keepAlive($lease['ID']);
```

## Configuration

```php
$etcd = new EtcdClient([
    'endpoints' => ['192.168.1.10:2379', '192.168.1.11:2379'],  // plusieurs nœuds
    'transport' => 'auto',  // auto (défaut) | http | grpc
    'driver'    => 'auto',  // auto (défaut) | curl | stream
    'scheme'    => 'http',  // http (défaut) | https
    'timeout'   => 5.0,     // secondes
    'retry'     => 3,       // nombre de réessais en cas d'échec de connexion
    'auth'      => [        // facultatif ; l'échange des identifiants contre un token exige https
        'user'     => 'root',
        'password' => 'secret',
    ],
]);
```

### Variables d'environnement

Sans configuration explicite, les variables d'environnement sont lues automatiquement :

| Variable | Défaut | Description |
|------|--------|------|
| `ETCD_ENDPOINTS` | `127.0.0.1:2379` | adresses multi-nœuds séparées par des virgules |
| `ETCD_TRANSPORT` | `auto` | auto / http / grpc |
| `ETCD_TIMEOUT` | `5.0` | délai d'expiration de la requête (secondes) |
| `ETCD_SCHEME` | `http` | http / https |
| `ETCD_RETRY` | `2` | nombre de réessais de connexion |
| `ETCD_DRIVER` | `auto` | chemin HTTP : auto / curl / stream |
| `ETCD_USER` | — | nom d'utilisateur etcd |
| `ETCD_PASSWORD` | — | mot de passe etcd |

## Référence API

### KV — opérations clé/valeur

```php
// écriture
$etcd->kv()->put('key', 'value', [
    'lease'       => 12345,    // ID de bail lié
    'prevKv'      => true,     // renvoie l'ancienne valeur avant écriture
    'ignoreValue' => false,
    'ignoreLease' => false,
]);

// lecture d'une clé unique
$etcd->kv()->get('/exact/key');

// lève une exception si absent
$kv = $etcd->kv()->getOrFail('/exact/key');

// balayage par préfixe
$etcd->kv()->getByPrefix('/prefix/');

// requête par plage (paramètres complets)
$etcd->kv()->get('/start', [
    'rangeEnd'    => '/startz',      // clé de fin de plage
    'limit'       => 100,             // nombre maximal d'entrées renvoyées
    'revision'    => 42,              // numéro de version du snapshot
    'sortOrder'   => 'ascend',        // none | ascend | descend
    'sortTarget'  => 'key',           // key | version | create | mod | value
    'serializable'=> true,            // ignore le consensus Raft (plus rapide, peut être périmé)
    'keysOnly'    => true,            // renvoie seulement les clés, pas les valeurs
    'countOnly'   => false,           // renvoie seulement le nombre
    'minModRevision'    => 100,       // seulement les clés modifiées à partir de cette révision
    'maxModRevision'    => 200,
    'minCreateRevision' => 100,       // filtrer par révision de création
    'maxCreateRevision' => 200,
]);

// suppression
$etcd->kv()->delete('/key');
$etcd->kv()->deleteByPrefix('/prefix/');
$etcd->kv()->delete('/key', ['prevKv' => true]);  // renvoie aussi la valeur supprimée

// transaction (CAS atomique)
$etcd->kv()->txn(
    compare: [
        ['result' => 0, 'target' => 3, 'key' => '/counter', 'value' => '100']
    ],
    success: [
        ['request_put' => ['key' => '/counter', 'value' => '101']]
    ],
    failure: [
        ['request_put' => ['key' => '/counter', 'value' => '1']]
    ]
);

// transaction imbriquée : une branche peut contenir une autre transaction
$etcd->kv()->txn(
    compare: [['result' => 0, 'target' => 3, 'key' => '/lock', 'value' => 'free']],
    success: [[
        'request_put' => ['key' => '/lock', 'value' => 'mine'],
        'request_txn' => [                       // transaction interne
            'compare' => [['result' => 0, 'target' => 1, 'key' => '/lock', 'create_revision' => 0]],
            'success' => [['request_put' => ['key' => '/log', 'value' => 'acquired']]],
            'failure' => [],
        ],
    ]],
    failure: []
);

// compacte les versions historiques (libère de l'espace)
$etcd->kv()->compact(1000);
```

**Constantes de cible de comparaison (target) :** `0`=VERSION, `1`=CREATE, `2`=MOD, `3`=VALUE, `4`=LEASE  
**Constantes de résultat de comparaison (result) :** `0`=EQUAL, `1`=GREATER, `2`=LESS, `3`=NOT_EQUAL

### Watch — écoute des changements

```php
// écoute d'une clé unique (mode bloquant, à lancer dans une coroutine / un process dédié)
$etcd->watch()->watch('/config/key', function (array $events) {
    foreach ($events as $event) {
        // $event: ['type' => 'PUT'|'DELETE', 'kv' => [...], 'prev_kv' => [...]|null]
        echo "{$event['type']} {$event['kv']['key']} = {$event['kv']['value']}\n";
    }
});

// écoute des changements de toutes les clés sous un préfixe
$etcd->watch()->watchPrefix('/config/', $callback, [
    'startRevision' => 100,       // à partir de la version indiquée
    'prevKv'        => true,      // les événements DELETE renvoient l'ancienne valeur
    'progressNotify'=> true,      // envoie périodiquement un événement vide (heartbeat)
]);
```

**Arrêter un watch :** `watch()` bloque indéfiniment ; donnez-lui un `WatchHandle` et vous pourrez l'arrêter depuis l'extérieur (le besoin habituel d'un processus longue durée qui se termine sur SIGTERM) :

```php
use Erikwang2013\Etcd\Support\WatchHandle;

$handle = new WatchHandle();
pcntl_async_signals(true);
pcntl_signal(SIGTERM, fn() => $handle->cancel());

$etcd->watch()->watchPrefix('/config/', $onEvent, ['handle' => $handle]);
```

Après `cancel()`, `watch()` **revient normalement** (aucune exception, rien à intercepter). Même sur une clé inactive, il sort en une seconde environ — le driver curl le détecte via le callback périodique de cURL, le driver stream via un cycle d'inactivité avec un délai de lecture de 200 ms.

**Reconnexion :** en cas de coupure, le Watch se réabonne à partir de `lastRevision + 1` (`start_revision` est **inclusif**, reprendre à l'ancienne valeur rejouerait le dernier événement). Le basculement ne perd aucun événement et n'en livre aucun deux fois.

**Politique de réessai :** seuls les échecs qui prouvent que la connexion n'a jamais été établie (connexion refusée / échec DNS) sont réessayés, et les RPC en lecture seule (range, status, memberlist, etc.) tolèrent en plus les 5xx et les timeouts. Les écritures qui rencontrent un 5xx ou un timeout de lecture ne sont **pas** réessayées — la requête a peut-être déjà pris effet, et la rejouer applique un CAS deux fois, voire produit une « réponse faussement assurée » (le réessai voit sa propre première écriture et annonce un CAS en échec alors qu'il a en fait gagné).

### Lease — leases

```php
// création du bail
$lease = $etcd->lease()->grant(300);             // TTL de 300 secondes
$lease = $etcd->lease()->grant(300, 99999);      // ID de bail explicite

// renouvellement (une fois)
$result = $etcd->lease()->keepAlive($lease['ID']);
echo "TTL restant : {$result['TTL']} secondes";

// consulter l'état du bail
$info = $etcd->lease()->timeToLive($lease['ID']);
$info = $etcd->lease()->timeToLive($lease['ID'], true);  // avec la liste des clés liées

// lister tous les baux actifs
$leases = $etcd->lease()->list();

// révoquer le bail (toutes les clés liées sont supprimées immédiatement)
$etcd->lease()->revoke($lease['ID']);
```

**Cas typique :** à l'enregistrement d'un service, créer un lease + écrire la clé, puis appeler `keepAlive()` périodiquement comme heartbeat ; à l'arrêt du service, le lease expire et tout est nettoyé automatiquement.

### Auth — authentification et permissions

```php
$auth = $etcd->auth();

// === gestion des utilisateurs ===
$auth->user()->add('alice', 'password123');          // créer l'utilisateur
$auth->user()->get('alice');                         // voir l'utilisateur et ses rôles
$auth->user()->list();                               // lister tous les utilisateurs
$auth->user()->changePassword('alice', 'newpass');    // changer le mot de passe
$auth->user()->grantRole('alice', 'admin');          // accorder le rôle
$auth->user()->revokeRole('alice', 'admin');         // révoquer le rôle
$auth->user()->delete('alice');                      // supprimer l'utilisateur

// === gestion des rôles ===
$auth->role()->add('reader');                        // créer le rôle
$auth->role()->get('reader');                        // voir les permissions du rôle
$auth->role()->list();                               // lister tous les rôles

// accorder une permission (permType: 0=READ, 1=WRITE, 2=READWRITE)
$auth->role()->grantPermission('reader', 0, '/data/', '/data0');   // permission de lecture sur le préfixe /data/
$auth->role()->grantPermission('writer', 2, '/data/', '/data0');   // permission de lecture-écriture
$auth->role()->revokePermission('reader', '/data/', '/data0');     // révoquer la permission
$auth->role()->delete('reader');

// === activation de l'authentification ===
$auth->enable();           // activer l'authentification
$auth->disable();          // désactiver l'authentification
$status = $auth->status(); // ['enabled' => true, 'authRevision' => 5]
```

**Comment l'authentification se déroule :** etcd v3 n'accepte pas HTTP Basic — il exige d'abord d'échanger les identifiants contre un token (`POST /v3/auth/authenticate`), puis d'envoyer le token tel quel dans `Authorization: <token>` (un préfixe `Bearer` est refusé aussi). Une fois `auth.user` / `auth.password` configurés, le client le fait **automatiquement** et met le token en cache, en se ré-authentifiant une fois sur un 401 — aucun appel manuel n'est nécessaire. Vous pouvez aussi l'échanger vous-même :

```php
$token = $etcd->auth()->authenticate('root', 'secret');  // le token obtenu est réutilisé par les requêtes suivantes
```

L'envoi des identifiants exige `scheme => 'https'` : en http clair le constructeur refuse d'emblée (pour que le mot de passe ne circule jamais en clair).

### Cluster — gestion du cluster

```php
// voir les membres du cluster
$members = $etcd->cluster()->memberList();

// ajouter un membre
$etcd->cluster()->memberAdd(['http://node3:2380']);        // ajouter un membre Voting
$etcd->cluster()->memberAdd(['http://node4:2380'], true);  // ajouter un membre Learner

// modifier l'URL peer d'un membre
$etcd->cluster()->memberUpdate(123456, ['http://newnode:2380']);

// promouvoir un Learner en Voter
$etcd->cluster()->memberPromote(789012);

// retirer un membre
$etcd->cluster()->memberRemove(345678);
```

### Election — élection de leader

```php
// candidature : prenez d'abord un lease, puis présentez-vous ; retour seulement une fois élu, les perdants attendent (borné par $timeout)
$lease  = $etcd->lease()->grant(30);
$leader = $etcd->election()->campaign('/my-election', 'node-a', $lease['ID'], 5.0);
// → ['name' => ..., 'key' => ..., 'rev' => ..., 'lease' => ...]

// leader actuel (null si personne n'est élu)
$current = $etcd->election()->leader('/my-election');

// céder sa place
$etcd->election()->resign($leader);
```

Sur la passerelle HTTP, `campaign()` est une **réponse tamponnée** — elle ne revient qu'une fois élu, donc `$timeout` borne l'attente. Pour suivre les changements de leader dans la durée, utilisez `observe()`.

**Attention (piège silencieux mesuré) :** `proclaim()` / `resign()` exigent un **tableau descripteur de leader complet** (name, key et rev tous présents). S'il en manque un, etcd renvoie **HTTP 200 sans rien faire** — on croit avoir libéré, alors que le leader est toujours là. Ces deux méthodes valident donc le descripteur avant l'envoi et lèvent une exception s'il est incomplet ; utilisez toujours les retours de `campaign()` / `leader()`, n'en fabriquez pas.

**Autres comportements mesurés :** une candidature qui échoue en cours de requête est **retirée** par le serveur (un timeout d'`acquire()` peut donc signaler l'échec sans risque, sans devenir un « détenteur caché ») ; si personne n'est élu, `leader()` renvoie `null` (le serveur répond 500 `election: no leader`, un état normal et non une erreur).

### Lock — verrou distribué

```php
$lock = $etcd->lock()->acquire('/my-lock', ttl: 30, timeout: 5.0);
// ... section critique ...
$etcd->lock()->release($lock);
```

**C'est une implémentation côté client bâtie sur Election, pas un verrou côté serveur.** La passerelle HTTP d'etcd 3.5 **n'expose pas** `/v3/lock/*` (mesuré : 404), l'exclusion mutuelle vient donc de « candidature Election + lease » — la même approche que le paquet Go `concurrency` d'etcd. Si le détenteur est tué par `SIGKILL`, le verrou se libère tout seul à l'expiration du lease, sans nettoyage manuel.

### Maintenance — exploitation

```php
// voir l'état du nœud
$status = $etcd->maintenance()->status();
// ['version' => '3.5.0', 'dbSize' => 24576, 'leader' => 123, 'raftIndex' => 1000, ...]

// gestion des alarmes
$alarms = $etcd->maintenance()->alarm();                    // voir les alarmes
$etcd->maintenance()->alarm(action: 2, alarm: 1, memberID: $alarms['alarms'][0]['memberID']);           // effacer l'alarme NOSPACE

// défragmentation (récupère l'espace de stockage)
$etcd->maintenance()->defragment();

// vérification du hash KV
$hash = $etcd->maintenance()->hash();

// récupérer un snapshot (données binaires, à écrire dans un fichier)
$snapshot = $etcd->maintenance()->snapshot();
file_put_contents('/backup/etcd-snapshot.db', $snapshot);

// pour une grosse base, écrire en flux sur le disque : ne pas charger toute la base en mémoire
$bytes = $etcd->maintenance()->snapshotTo('/backup/etcd-snapshot.db');
// écrit d'abord un fichier temporaire et ne renomme qu'après vérification du digest sha256
// des 32 derniers octets, donc une écriture interrompue ne laisse jamais un fichier qui ressemble à une sauvegarde ; renvoie le nombre d'octets écrits.
```

## Modes de transport

| Mode | État | Dépendances | Cas d'usage |
|------|------|------|---------|
| **HTTP** | disponible | ext-curl / flux / PSR-18 (au choix) | aucune extension requise, opérationnel immédiatement |
| **gRPC** | RPC unaires | ext-grpc + grpc/grpc + messages protobuf générés | hautes performances ; streaming et Election passent par HTTP |
| **auto** | par défaut | — | actuellement identique à `http` (voir ci-dessous) |

`auto` équivaut à `http` : gRPC ne couvre pour l'instant que les RPC unaires — les appels en streaming comme watch / snapshot, ainsi qu'Election, doivent toujours passer par HTTP ; basculer automatiquement retirerait silencieusement la moitié des fonctionnalités aux utilisateurs qui ont l'extension installée. Seul un `'transport' => 'grpc'` explicite le sélectionne.

**État actuel du transport gRPC (à lire) :**
- **Implémenté** : les RPC unaires (`send()`) — classes de messages générées avec `protoc` depuis le `rpc.proto` d'etcd v3.5 ; le corps de requête est assemblé en messages typés, noms et types de champs garantis par le proto.
- **Non implémenté** : les appels en streaming comme watch et snapshot, ainsi que `/v3/election/*` (c'est un autre proto, `v3electionpb`) — ces chemins sont **refusés nommément** avec la raison, jamais d'échec silencieux.
- **Pas de validation de bout en bout** : l'environnement de développement de ce projet n'a pas `ext-grpc`, donc l'ouverture du canal, les metadata d'identification, `_simpleRequest`, les délais et la correspondance des codes de statut sont **écrits à la main d'après le modèle de sortie de grpc_php_plugin et n'ont jamais été exercés par un appel réel**. La génération des messages et l'assemblage des requêtes sont testés, l'aller-retour réseau non. Si vous voulez utiliser gRPC, vérifiez-le vous-même avant la production.

### Configurer manuellement le client HTTP PSR-18

```php
use Erikwang2013\Etcd\Transport\HttpTransport;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;

$transport = new HttpTransport(['127.0.0.1:2379'], ['timeout' => 3.0]);
$transport->setHttpClient(
    new Client(['timeout' => 3]),
    new HttpFactory(),
    new HttpFactory()
);
```

## Intégration aux frameworks

### Laravel

Prêt à l'emploi après installation. La clé `extra.laravel` de composer.json déclenche la découverte automatique du ServiceProvider et de la Facade.

```php
// via la Facade
use Etcd;
Etcd::kv()->put('/foo', 'bar');
$val = Etcd::kv()->get('/foo');

// via l'injection de dépendances
use Erikwang2013\Etcd\EtcdClient;

class MyService
{
    public function __construct(private EtcdClient $etcd) {}

    public function work(): void
    {
        $this->etcd->kv()->put('/key', 'value');
    }
}
```

Publier le fichier de configuration :

```bash
php artisan vendor:publish --tag=etcd-config
# → config/etcd.php
```

Configuration `.env` :

```env
ETCD_ENDPOINTS=10.0.0.1:2379,10.0.0.2:2379
ETCD_USER=root
ETCD_PASSWORD=secret
```

### Hyperf

Prêt à l'emploi après installation. Hyperf découvre automatiquement le `ConfigProvider`.

```php
use Erikwang2013\Etcd\EtcdClient;
use Hyperf\Di\Annotation\Inject;

class MyService
{
    #[Inject]
    private EtcdClient $etcd;

    public function work(): void
    {
        $this->etcd->kv()->put('/key', 'value');
    }
}

// ou directement make
$etcd = make(EtcdClient::class);
```

Publier la configuration :

```bash
php bin/hyperf.php vendor:publish erikwang2013/etcd
# → config/autoload/etcd.php
```

### ThinkPHP

1. Après installation, enregistrez-la dans `app/service.php` :

```php
return [
    Erikwang2013\Etcd\Adapter\ThinkPHP\Service::class,
];
```

2. Créez le fichier de configuration `config/etcd.php`.

Utilisation :

Vérifié sur ThinkPHP 8.1 : `php think service:discover` se termine sans erreur et le conteneur résout `'etcd'` et `EtcdClient::class` vers la même instance de client.

```php
// via la Facade
use Erikwang2013\Etcd\Adapter\ThinkPHP\Facade;
Facade::kv()->put('/key', 'value');

// via le conteneur
app('etcd')->kv()->get('/key');
```

### Webman

Prêt à l'emploi après installation, aucune configuration supplémentaire.

```php
use Erikwang2013\Etcd\EtcdClient;

$etcd = EtcdClient::instance();
$etcd->kv()->put('/key', 'value');
```

Pour personnaliser la configuration, éditez `plugin/erikwang2013/etcd/config/etcd.php`.

### Yii2

Fonctionne dès l'installation. Déclarez le composant dans la configuration de l'application : `extra.bootstrap` lie `EtcdClient` au conteneur d'injection, l'injection par constructeur reçoit donc l'instance détenue par le composant (installation avec `--no-plugins` : ajoutez `Erikwang2013\Etcd\Adapter\Yii\Bootstrap::class` au tableau `bootstrap`).

```php
// config/web.php
return [
    'components' => [
        'etcd' => [
            'class'   => Erikwang2013\Etcd\Adapter\Yii\Component::class,
            'options' => [                          // omis → variables d'environnement ETCD_*
                'endpoints' => ['10.0.0.1:2379'],
                'timeout'   => 3.0,
            ],
        ],
    ],
];
```

```php
use Erikwang2013\Etcd\EtcdClient;

// via le composant
Yii::$app->etcd->kv()->put('/key', 'value');
$val = Yii::$app->etcd->kv()->get('/key');

// via l'injection de dépendance
class MyService
{
    public function __construct(private EtcdClient $etcd) {}

    public function work(): void
    {
        $this->etcd->kv()->put('/key', 'value');
    }
}
```

### Yii3

Fonctionne dès l'installation. yiisoft/config fusionne la déclaration `config-plugin` du paquet dans les groupes `params` et `di` : `EtcdClient` est donc dans le conteneur (yiisoft/di ne garde que des instances partagées — chaque injection reçoit le même client).

```php
// config/common/params.php — omis → valeurs par défaut de config/etcd.php (variables ETCD_*);
// si vous l'écrivez, la clé est remplacée en entier : listez tous les champs utiles
return [
    'erikwang2013/etcd' => [
        'endpoints' => ['10.0.0.1:2379'],
        'timeout'   => 3.0,
    ],
];
```

```php
use Erikwang2013\Etcd\EtcdClient;

// n'importe quelle action / service : l'injection par le conteneur suffit
class MyService
{
    public function __construct(private EtcdClient $etcd) {}

    public function work(): void
    {
        $this->etcd->kv()->put('/key', 'value');
    }
}
```

## Gestion des exceptions

```php
use Erikwang2013\Etcd\Exception\{
    EtcdException,
    ConnectionException,
    AuthException,
    KeyNotFoundException,
};

try {
    $etcd->kv()->put('/key', 'value');
} catch (ConnectionException $e) {
    // nœud etcd injoignable (panne réseau, arrêt)
} catch (AuthException $e) {
    // échec d'authentification (utilisateur ou mot de passe incorrect)
} catch (KeyNotFoundException $e) {
    // clé inexistante lors d'un getOrFail()
} catch (EtcdException $e) {
    // autre erreur côté serveur etcd
}
```

## Structure du projet

```
erikwang2013/etcd/
├── composer.json                    # définition du paquet : autoload PSR-4 + auto-découverte Laravel / Hyperf / Yii2 / Yii3
├── phpunit.xml.dist                 # configuration PHPUnit (suite unit)
├── protos/                          # proto amont d'etcd v3.5 + script de génération + sortie générée (pour gRPC)
├── .github/workflows/ci.yml         # garde-fou avant fusion : matrice unit / socle de syntaxe / intégration / doc i18n
├── config/etcd.php                  # configuration par défaut, publiée par chaque framework (lit les variables ETCD_*)
├── .github/workflows/release.yml    # tag et publication automatiques au push sur main
├── scripts/i18n/                    #   outillage doc : catalogues, générateur de schémas, vérification des traductions
├── docs/                            # documentation et diagrammes
│   ├── design-cn.md                 #   document de conception
│   ├── i18n/                        #   README et schémas localisés en 13 langues
│   ├── pet.svg                      #   la mascotte du projet, Etchy
│   ├── architecture.svg             #   diagramme d'architecture
│   ├── features.svg                 #   diagramme de conception fonctionnelle
│   └── lifecycle.svg                #   diagramme de cycle de vie
├── src/
│   ├── EtcdClient.php               # façade de plus haut niveau + singleton : accès aux huit sous-systèmes
│   ├── Mascot.php                   # point d'entrée vers la mascotte Etchy (svg / dataUri / path)
│   ├── Install.php                  # hook du plugin Webman (WEBMAN_PLUGIN)
│   ├── Transport/                   # couche transport
│   │   ├── TransportInterface.php   #   abstraction de transport : send / sendRaw / watch
│   │   ├── TransportSelector.php    #   sélection automatique auto / http / grpc
│   │   ├── HttpTransport.php        #   transport HTTP JSON (complet et opérationnel)
│   │   ├── GrpcTransport.php        #   transport gRPC (RPC unaires ; streaming refusé avec la raison)
│   │   └── GrpcStub.php             #   sous-classe de Grpc\BaseStub (fichier séparé, non chargé sans l'extension)
│   ├── Kv/KvClient.php              # lecture-écriture KV / balayage par préfixe / transactions / compaction
│   ├── Watch/WatchClient.php        # écoute des changements Watch + réabonnement après coupure
│   ├── Lease/LeaseClient.php        # baux Lease grant / keepAlive / revoke
│   ├── Auth/                        # authentification et autorisation Auth
│   │   ├── AuthClient.php           #   activation et état de l'authentification
│   │   ├── UserClient.php           #   CRUD des utilisateurs + liaison des rôles
│   │   └── RoleClient.php           #   CRUD des rôles + permissions
│   ├── Cluster/ClusterClient.php    # gestion des membres du cluster Cluster
│   ├── Election/                    # Election — élection (campaign / leader / observe / resign)
│   ├── Lock/LockClient.php          # Lock — verrou distribué (bâti sur Election, la passerelle n'a pas /v3/lock/*)
│   ├── Maintenance/                 # exploitation Maintenance : status / alarm / defrag / snapshot
│   ├── Exception/                   # hiérarchie des exceptions
│   ├── Support/                     # décodage partagé : KeyValue / Int64, WatchHandle d'annulation
│   └── Adapter/                     # adaptateurs de framework
│       ├── Laravel/                 #   ServiceProvider + Facade
│       ├── Hyperf/                  #   ConfigProvider
│       ├── ThinkPHP/                #   Service + Facade
│       ├── Yii/                     #   Component + Bootstrap
│       └── Yii3/                    #   config-plugin (params + di)
└── tests/
    ├── Unit/                        # tests unitaires (par client / transport / adaptateur / classe de message)
    ├── transport_test.php           # tests d'intégration (contre un vrai etcd)
    └── Support/                     # FakeTransport, stubs HTTP PSR
```

## Tests

```bash
composer install
vendor/bin/phpunit --no-coverage tests/Unit     # tests unitaires (stubs en mémoire, 277 tests / 1141 assertions)

# intégration : la suite embarque sa propre passerelle factice qui reproduit la vraie (framing chunked + enveloppe {"result":…} + int64 en chaînes)
php -d zend.assertions=1 -d assert.exception=1 tests/transport_test.php
```

La suite compte actuellement 277 tests unitaires / 1141 assertions et 41 cas d'intégration ; tout passe sur PHP 8.5.6 et 8.6.1 (8.6 n'affiche qu'un seul avertissement de dépréciation provenant de `google/protobuf` lui-même).

**Vérification sur un vrai cluster (recommandée) :** donnez à la même suite l'adresse d'un etcd réel — elle exécute les mêmes cas et vérifie que la passerelle factice et la vraie concordent (framing, enveloppe, encodage int64) :

```bash
docker run -d --name etcd -p 2379:2379 quay.io/coreos/etcd:v3.5.17 \
  /usr/local/bin/etcd --name n1 --data-dir /d \
  --listen-client-urls http://0.0.0.0:2379 --advertise-client-urls http://127.0.0.1:2379 \
  --listen-peer-urls http://0.0.0.0:2380 --initial-advertise-peer-urls http://127.0.0.1:2380 \
  --initial-cluster n1=http://127.0.0.1:2380

ETCD_REAL=127.0.0.1:2379 php -d zend.assertions=1 -d assert.exception=1 tests/transport_test.php
```

> Pourquoi cela vaut la peine : ce projet a un jour porté une série de défauts (watch totalement inopérant, neuf
> méthodes sans argument renvoyant 400, keepAlive levant toujours) alors que 40+ tests étaient verts — le fixture et
> la vraie passerelle différaient **à la fois dans le framing et dans l'enveloppe**. Ils sont corrigés, et ce mode différentiel empêche la même classe de bug de repasser.

La documentation et les schémas sont eux aussi tenus cohérents par des scripts :

```bash
python3 scripts/i18n/check_translations.py      # 13 traductions : sélecteur, liens, catalogue, structure des blocs
python3 scripts/i18n/build_diagrams.py --check --all   # schémas en 13 langues : chaque chaîne mesurée
python3 scripts/i18n/sync_zh_readme.py --check  # copie zh synchronisée avec le README racine
```

La CI (`.github/workflows/ci.yml`) exécute tout cela : tests unitaires sur PHP 8.2–8.6, plancher syntaxique sur PHP 8.0/8.1, la suite d'intégration (dont le passage différentiel contre un etcd réel dans un conteneur de service) et les trois vérifications documentaires.

## Architecture et diagrammes

Les trois diagrammes suivent l'ordre « structure → capacités → séquence » et sont consultables séparément :

| Diagramme | Question traitée | Fichier |
|----|-----------|------|
| Architecture | en combien de couches, dans quel sens vont les dépendances, comment les erreurs sont triées | [`diagrams/fr/architecture.svg`](diagrams/fr/architecture.svg) |
| Conception fonctionnelle | quelles méthodes offre chaque sous-système, quels contrats de comportement | [`diagrams/fr/features.svg`](diagrams/fr/features.svg) |
| Cycle de vie | comment se déroulent une requête / un watch / un lease | [`diagrams/fr/lifecycle.svg`](diagrams/fr/lifecycle.svg) |

### Architecture

![Diagramme d'architecture](diagrams/fr/architecture.svg)

### Conception fonctionnelle

![Diagramme de conception fonctionnelle](diagrams/fr/features.svg)

### Cycle de vie

![Diagramme de cycle de vie](diagrams/fr/lifecycle.svg)

### Utiliser Etchy dans votre code

Les visuels sont livrés avec le paquet ; `Mascot` est l'unique point d'entrée pour les récupérer, inutile d'en recopier une version pour un panneau d'admin / une page de statut :

```php
use Erikwang2013\Etcd\Mascot;

echo Mascot::svg();                                          // code SVG, à inliner directement
echo '<img src="' . Mascot::dataUri() . '" alt="Etchy">';    // data URI, indépendant du répertoire web
copy(Mascot::path(), __DIR__ . '/public/etcd.svg');          // ou à copier soi-même dans un répertoire statique
```

Sous Laravel, publication directe vers `public/` :

```bash
php artisan vendor:publish --tag=etcd-assets
# → public/vendor/etcd/pet.svg
```

## Le libre, c'est difficile — merci de soutenir / Support This Project

<p align="center">
  <table>
    <tr>
      <td align="center"><b>微信 / WeChat</b></td>
      <td align="center"><b>支付宝 / Alipay</b></td>
    </tr>
    <tr>
      <td align="center"><img src="../weixinpay.png" alt="微信支付" width="130" height="130" /></td>
      <td align="center"><img src="../alipay.png" alt="支付宝支付" width="130" height="130" /></td>
    </tr>
  </table>
</p>

---

## License

MIT — Copyright (c) 2026 [erik](https://erik.xyz) <erik@erik.xyz>
