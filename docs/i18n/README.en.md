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
  <img src="../pet.svg" alt="Project mascot Etchy" width="200" />
</p>

<p align="center">
  <b>Etchy</b> · a little elephant wearing a three-node Raft cluster and carrying <code>k/v</code> and <code>rev</code> on its trunk —<br/>
  it guards your config and your leases: reconnects when dropped, cleans up when expired.
</p>

A PHP etcd v3 client — dual-mode transport (full-featured HTTP / gRPC unary RPCs), covering the full etcd v3 API (KV / Watch / Lease / Auth / Cluster / Maintenance / Election / Lock), with first-class **Laravel / Hyperf / ThinkPHP / Webman / Yii2 / Yii3** adapters.

## Requirements

- PHP >= 8.0 (tested on PHP 8.5/8.6)
- etcd v3.x server
- Any one HTTP path: ext-curl, PHP's stream wrapper (allow_url_fopen), or a PSR-18 client of your own — picked automatically, with a clear error when none is available

## Installation

```bash
composer require erikwang2013/etcd
```

### Plain PHP (no framework)

No framework, no PSR-18 implementation and no ext-curl needed — ext-curl is used when loaded, and the client falls back to PHP's own stream wrapper when it is not.

```php
<?php
require __DIR__ . '/vendor/autoload.php';   // your autoload

use Erikwang2013\Etcd\EtcdClient;

$etcd = new EtcdClient(['endpoints' => ['127.0.0.1:2379']]);

$etcd->kv()->put('/app/config', '{"debug":true}');
echo $etcd->kv()->getOrFail('/app/config')['value'], "\n";

// which path is actually in use: curl / stream / none
var_dump(Erikwang2013\Etcd\Transport\HttpTransport::detectDriver());
```

Force one with `'driver' => 'stream'` (default `auto`). When none of the three is available the request raises a catchable `ConnectionException` explaining how to enable one.

## Quick start

```php
use Erikwang2013\Etcd\EtcdClient;

$etcd = new EtcdClient(['endpoints' => ['127.0.0.1:2379']]);

// write
$etcd->kv()->put('/app/config', '{"debug":true}');

// read
$result = $etcd->kv()->get('/app/config');
print_r($result['kvs'][0]);  // ['key' => '/app/config', 'value' => '{"debug":true}', ...]

// throws when the key is missing
$kv = $etcd->kv()->getOrFail('/app/config');

// prefix scan
$all = $etcd->kv()->getByPrefix('/app/');
echo "{$all['count']} keys\n";

// delete
$etcd->kv()->delete('/app/config');
$etcd->kv()->deleteByPrefix('/cache/');

// write with a lease (auto-deleted after 60 seconds)
$lease = $etcd->lease()->grant(60);
$etcd->kv()->put('/session/123', 'active', ['lease' => $lease['ID']]);

// renew
$etcd->lease()->keepAlive($lease['ID']);
```

## Configuration

```php
$etcd = new EtcdClient([
    'endpoints' => ['192.168.1.10:2379', '192.168.1.11:2379'],  // multiple nodes
    'transport' => 'auto',  // auto (default) | http | grpc
    'driver'    => 'auto',  // auto (default) | curl | stream
    'scheme'    => 'http',  // http (default) | https
    'timeout'   => 5.0,     // seconds
    'retry'     => 3,       // connection failure retries
    'auth'      => [        // optional; exchanging credentials for a token needs https
        'user'     => 'root',
        'password' => 'secret',
    ],
]);
```

### Environment variables

When no config is passed, these are read automatically:

| Variable | Default | Description |
|----------|---------|-------------|
| `ETCD_ENDPOINTS` | `127.0.0.1:2379` | comma-separated node addresses |
| `ETCD_TRANSPORT` | `auto` | auto / http / grpc |
| `ETCD_TIMEOUT` | `5.0` | request timeout (seconds) |
| `ETCD_SCHEME` | `http` | http / https |
| `ETCD_RETRY` | `2` | connection retry count |
| `ETCD_DRIVER` | `auto` | HTTP path: auto / curl / stream |
| `ETCD_USER` | — | etcd username |
| `ETCD_PASSWORD` | — | etcd password |

## API reference

### KV — key/value operations

```php
// write
$etcd->kv()->put('key', 'value', [
    'lease'       => 12345,    // bind a lease ID
    'prevKv'      => true,     // return the previous value
    'ignoreValue' => false,
    'ignoreLease' => false,
]);

// read a single key
$etcd->kv()->get('/exact/key');

// throw when missing
$kv = $etcd->kv()->getOrFail('/exact/key');

// prefix scan
$etcd->kv()->getByPrefix('/prefix/');

// range query (full parameter set)
$etcd->kv()->get('/start', [
    'rangeEnd'    => '/startz',      // end of the range
    'limit'       => 100,             // max results
    'revision'    => 42,              // snapshot revision
    'sortOrder'   => 'ascend',        // none | ascend | descend
    'sortTarget'  => 'key',           // key | version | create | mod | value
    'serializable'=> true,            // skip Raft consensus (faster, may be stale)
    'keysOnly'    => true,            // keys without values
    'countOnly'   => false,           // count only
    'minModRevision'    => 100,       // only keys modified at or after this revision
    'maxModRevision'    => 200,
    'minCreateRevision' => 100,       // filter by creation revision
    'maxCreateRevision' => 200,
]);

// delete
$etcd->kv()->delete('/key');
$etcd->kv()->deleteByPrefix('/prefix/');
$etcd->kv()->delete('/key', ['prevKv' => true]);  // also return the deleted value

// transaction (atomic CAS)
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

// nested transaction: a branch may contain another transaction
$etcd->kv()->txn(
    compare: [['result' => 0, 'target' => 3, 'key' => '/lock', 'value' => 'free']],
    success: [[
        'request_put' => ['key' => '/lock', 'value' => 'mine'],
        'request_txn' => [                       // inner transaction
            'compare' => [['result' => 0, 'target' => 1, 'key' => '/lock', 'create_revision' => 0]],
            'success' => [['request_put' => ['key' => '/log', 'value' => 'acquired']]],
            'failure' => [],
        ],
    ]],
    failure: []
);

// compact history (reclaim storage)
$etcd->kv()->compact(1000);
```

**Compare targets:** `0`=VERSION, `1`=CREATE, `2`=MOD, `3`=VALUE, `4`=LEASE
**Compare results:** `0`=EQUAL, `1`=GREATER, `2`=LESS, `3`=NOT_EQUAL

### Watch — change notifications

```php
// watch a single key (blocking; run it in a coroutine or a separate process)
$etcd->watch()->watch('/config/key', function (array $events) {
    foreach ($events as $event) {
        // $event: ['type' => 'PUT'|'DELETE', 'kv' => [...], 'prev_kv' => [...]|null]
        echo "{$event['type']} {$event['kv']['key']} = {$event['kv']['value']}\n";
    }
});

// watch every key under a prefix
$etcd->watch()->watchPrefix('/config/', $callback, [
    'startRevision' => 100,       // start from a revision
    'prevKv'        => true,      // DELETE events carry the old value
    'progressNotify'=> true,      // periodic empty events (heartbeat)
]);
```

**Stopping a watch:** `watch()` blocks forever; hand it a `WatchHandle` and you can stop it from the outside (the usual requirement for a long-running process shutting down on SIGTERM):

```php
use Erikwang2013\Etcd\Support\WatchHandle;

$handle = new WatchHandle();
pcntl_async_signals(true);
pcntl_signal(SIGTERM, fn() => $handle->cancel());

$etcd->watch()->watchPrefix('/config/', $onEvent, ['handle' => $handle]);
```

After `cancel()`, `watch()` **returns normally** (no exception, nothing to catch). Even on an idle key it exits within about a second — the curl driver notices via cURL's periodic callback, the stream driver via a 200ms read-timeout idle cycle.

**Reconnect:** when the watch connection drops it resubscribes from `lastRevision + 1` (`start_revision` is **inclusive**, so resuming at the old value would replay the last event). Failover loses no events and delivers none twice.

**Retry policy:** only failures that prove the connection was never established (connection refused / DNS failure) are retried, and read-only RPCs (range, status, memberlist, …) additionally tolerate 5xx and timeouts. Writes that hit a 5xx or a read timeout are **not** retried — the request may already have taken effect, and replaying it applies a CAS twice, or even produces a confidently wrong answer (the retry sees its own first write and reports the CAS as failed when it actually won).

### Lease — TTL

```php
// create a lease
$lease = $etcd->lease()->grant(300);             // 300 second TTL
$lease = $etcd->lease()->grant(300, 99999);      // with an explicit lease ID

// renew once
$result = $etcd->lease()->keepAlive($lease['ID']);
echo "TTL remaining: {$result['TTL']}s";

// inspect a lease
$info = $etcd->lease()->timeToLive($lease['ID']);
$info = $etcd->lease()->timeToLive($lease['ID'], true);  // include bound keys

// list every active lease
$leases = $etcd->lease()->list();

// revoke (every bound key is deleted immediately)
$etcd->lease()->revoke($lease['ID']);
```

**Typical use:** create a lease and write your key on service registration, then call `keepAlive()` on a timer; when the service stops, the lease expires and everything is cleaned up.

### Auth — authentication and permissions

```php
$auth = $etcd->auth();

// === user management ===
$auth->user()->add('alice', 'password123');          // create a user
$auth->user()->get('alice');                         // inspect a user's roles
$auth->user()->list();                               // list users
$auth->user()->changePassword('alice', 'newpass');    // change a password
$auth->user()->grantRole('alice', 'admin');          // grant a role
$auth->user()->revokeRole('alice', 'admin');         // revoke a role
$auth->user()->delete('alice');                      // delete a user

// === role management ===
$auth->role()->add('reader');                        // create a role
$auth->role()->get('reader');                        // inspect permissions
$auth->role()->list();                               // list roles

// grant a permission (permType: 0=READ, 1=WRITE, 2=READWRITE)
$auth->role()->grantPermission('reader', 0, '/data/', '/data0');   // read /data/ prefix
$auth->role()->grantPermission('writer', 2, '/data/', '/data0');   // read and write
$auth->role()->revokePermission('reader', '/data/', '/data0');     // revoke
$auth->role()->delete('reader');

// === auth switch ===
$auth->enable();           // turn auth on
$auth->disable();          // turn auth off
$status = $auth->status(); // ['enabled' => true, 'authRevision' => 5]
```

**How authentication happens:** etcd v3 does not accept HTTP Basic — it wants credentials exchanged for a token first (`POST /v3/auth/authenticate`), after which the token is sent bare as `Authorization: <token>` (a `Bearer` prefix is rejected too). Once `auth.user` / `auth.password` are configured, the client does this **automatically** and caches the token, re-authenticating once on a 401, with no manual call needed. You can also exchange it yourself:

```php
$token = $etcd->auth()->authenticate('root', 'secret');  // the token is reused by subsequent requests
```

Sending credentials requires `scheme => 'https'`: over plain http the constructor refuses outright (so the password never travels in the clear).

### Cluster — cluster management

```php
// list members
$members = $etcd->cluster()->memberList();

// add a member
$etcd->cluster()->memberAdd(['http://node3:2380']);        // voting member
$etcd->cluster()->memberAdd(['http://node4:2380'], true);  // learner

// change a member's peer URL
$etcd->cluster()->memberUpdate(123456, ['http://newnode:2380']);

// promote a learner to voter
$etcd->cluster()->memberPromote(789012);

// remove a member
$etcd->cluster()->memberRemove(345678);
```

### Election — leader election

```php
// campaign: take a lease first, then run; it only returns once you win, losers wait (bounded by $timeout)
$lease  = $etcd->lease()->grant(30);
$leader = $etcd->election()->campaign('/my-election', 'node-a', $lease['ID'], 5.0);
// → ['name' => ..., 'key' => ..., 'rev' => ..., 'lease' => ...]

// current leader (null when nobody has won)
$current = $etcd->election()->leader('/my-election');

// step down
$etcd->election()->resign($leader);
```

On the HTTP gateway `campaign()` is a **buffered response** — it does not return until you win, so use `$timeout` to bound the wait. To track leader changes over the long run, use `observe()`.

**Note (a silent trap we measured):** `proclaim()` / `resign()` need a **complete leader descriptor array** (name, key and rev all present). Miss any one of them and etcd returns **HTTP 200 while doing nothing** — it looks like a successful release, but the leader is still there. Both methods therefore validate the descriptor before sending and throw on an incomplete one; always use the values returned by `campaign()` / `leader()`, never build your own.

**Other measured behaviour:** a campaign that fails mid-request is **withdrawn** by the server (so an `acquire()` timeout can safely report failure instead of turning into a hidden holder); when nobody is elected, `leader()` returns `null` (the server answers 500 `election: no leader`, which is a normal state, not an error).

### Lock — distributed lock

```php
$lock = $etcd->lock()->acquire('/my-lock', ttl: 30, timeout: 5.0);
// ... critical section ...
$etcd->lock()->release($lock);
```

**This is a client-side implementation built on top of Election, not a server-side lock.** etcd 3.5's HTTP gateway does **not** expose `/v3/lock/*` (measured: 404), so mutual exclusion comes from “Election campaign + lease” — the same approach as etcd's own Go `concurrency` package. If the holder is `SIGKILL`ed, the lock is released automatically once the lease expires, with no manual cleanup.

### Maintenance — operations

```php
// node status
$status = $etcd->maintenance()->status();
// ['version' => '3.5.0', 'dbSize' => 24576, 'leader' => 123, 'raftIndex' => 1000, ...]

// alarms
$alarms = $etcd->maintenance()->alarm();                    // inspect alarms
$etcd->maintenance()->alarm(action: 2, alarm: 1, memberID: $alarms['alarms'][0]['memberID']);           // clear a NOSPACE alarm

// defragment (reclaim storage)
$etcd->maintenance()->defragment();

// KV hash check
$hash = $etcd->maintenance()->hash();

// snapshot (raw binary, write it to a file)
$snapshot = $etcd->maintenance()->snapshot();
file_put_contents('/backup/etcd-snapshot.db', $snapshot);

// for a large database, stream to disk: don't read the whole DB into memory
$bytes = $etcd->maintenance()->snapshotTo('/backup/etcd-snapshot.db');
// it writes a temp file first and renames only after the trailing 32-byte sha256 digest verifies,
// so an interrupted write never leaves a file that looks like a backup; returns the bytes written.
```

## Transport modes

| Mode | Status | Requires | Good for |
|------|--------|----------|----------|
| **HTTP** | available | ext-curl / streams / PSR-18 (any one) | zero PHP extension dependencies, works right away |
| **gRPC** | unary RPCs | ext-grpc + grpc/grpc + generated protobuf messages | high throughput; streaming and Election still need HTTP |
| **auto** | default | — | currently the same as `http` (see below) |

`auto` is equivalent to `http`: gRPC currently covers unary RPCs only — streaming calls such as watch / snapshot, and Election too, still have to go over HTTP, so switching automatically would silently take away half the features of users who have the extension installed. Only an explicit `'transport' => 'grpc'` selects it.

**The state of the gRPC transport (please read):**
- **Implemented**: unary RPCs (`send()`) — message classes generated with `protoc` from etcd v3.5's `rpc.proto`; request bodies are assembled as typed messages, and field names and types are guaranteed by the proto.
- **Not implemented**: streaming calls such as watch and snapshot, plus `/v3/election/*` (that is a different proto, `v3electionpb`) — those paths are **refused by name** with the reason, never failing silently.
- **Not verified end to end**: this project's development environment has no `ext-grpc`, so opening the channel, credentials metadata, `_simpleRequest`, timeouts and status-code mapping are all **hand-written to follow grpc_php_plugin's output pattern and have never been exercised by a real call**. Message generation and request assembly are tested; the network round trip is not. If you want to use gRPC, verify it yourself before putting it in production.

### Configuring a PSR-18 HTTP client by hand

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

## Framework integration

### Laravel

Works out of the box — composer.json's `extra.laravel` auto-discovers the ServiceProvider and Facade.

```php
// facade
use Etcd;
Etcd::kv()->put('/foo', 'bar');
$val = Etcd::kv()->get('/foo');

// dependency injection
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

Publish the config file:

```bash
php artisan vendor:publish --tag=etcd-config
# → config/etcd.php
```

`.env`:

```env
ETCD_ENDPOINTS=10.0.0.1:2379,10.0.0.2:2379
ETCD_USER=root
ETCD_PASSWORD=secret
```

### Hyperf

Works out of the box — Hyperf auto-discovers the `ConfigProvider`.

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

// or resolve it directly
$etcd = make(EtcdClient::class);
```

Publish the config:

```bash
php bin/hyperf.php vendor:publish erikwang2013/etcd
# → config/autoload/etcd.php
```

### ThinkPHP

1. After installing, register the service in `app/service.php`:

```php
return [
    Erikwang2013\Etcd\Adapter\ThinkPHP\Service::class,
];
```

2. Create `config/etcd.php`.

Usage:

Verified on ThinkPHP 8.1: `php think service:discover` exits cleanly, and the container resolves `'etcd'` and `EtcdClient::class` to the same client instance.

```php
// facade
use Erikwang2013\Etcd\Adapter\ThinkPHP\Facade;
Facade::kv()->put('/key', 'value');

// container
app('etcd')->kv()->get('/key');
```

### Webman

Works out of the box, no extra configuration.

```php
use Erikwang2013\Etcd\EtcdClient;

$etcd = EtcdClient::instance();
$etcd->kv()->put('/key', 'value');
```

To customise it, edit `plugin/erikwang2013/etcd/config/etcd.php`.

### Yii2

Works out of the box. Register the component in your app config: `extra.bootstrap` binds `EtcdClient` into the DI container, so constructor injection resolves the very instance the component holds (installed with `--no-plugins`? add `Erikwang2013\Etcd\Adapter\Yii\Bootstrap::class` to the `bootstrap` array).

```php
// config/web.php
return [
    'components' => [
        'etcd' => [
            'class'   => Erikwang2013\Etcd\Adapter\Yii\Component::class,
            'options' => [                          // omit to fall back to the ETCD_* env vars
                'endpoints' => ['10.0.0.1:2379'],
                'timeout'   => 3.0,
            ],
        ],
    ],
];
```

```php
use Erikwang2013\Etcd\EtcdClient;

// through the component
Yii::$app->etcd->kv()->put('/key', 'value');
$val = Yii::$app->etcd->kv()->get('/key');

// through dependency injection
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

Works out of the box. yiisoft/config merges the package's `config-plugin` declaration into the `params` and `di` groups, so `EtcdClient` is in the container (yiisoft/di keeps only shared instances — every injection gets the same client).

```php
// config/common/params.php — omit it to use config/etcd.php defaults (ETCD_* env vars);
// if you do write it, the whole key is replaced — list every field you need
return [
    'erikwang2013/etcd' => [
        'endpoints' => ['10.0.0.1:2379'],
        'timeout'   => 3.0,
    ],
];
```

```php
use Erikwang2013\Etcd\EtcdClient;

// any action / service: just let the container inject it
class MyService
{
    public function __construct(private EtcdClient $etcd) {}

    public function work(): void
    {
        $this->etcd->kv()->put('/key', 'value');
    }
}
```

## Error handling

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
    // the etcd node is unreachable (network failure, node down)
} catch (AuthException $e) {
    // authentication failed (wrong username or password)
} catch (KeyNotFoundException $e) {
    // the key does not exist (from getOrFail())
} catch (EtcdException $e) {
    // any other etcd server error
}
```

## Project structure

```
erikwang2013/etcd/
├── composer.json                    # package definition: PSR-4 autoload + Laravel / Hyperf / Yii2 / Yii3 discovery
├── phpunit.xml.dist                 # PHPUnit config (unit suite)
├── protos/                          # etcd v3.5 upstream protos + generation script + generated output (for gRPC)
├── .github/workflows/ci.yml         # pre-merge gate: unit matrix / syntax floor / integration / i18n docs
├── config/etcd.php                  # default config published to each framework (reads ETCD_* env vars)
├── .github/workflows/release.yml    # auto-tag and release on push to main
├── scripts/i18n/                    #   docs tooling: catalogs, diagram builder, translation checks
├── docs/                            # documentation and diagrams
│   ├── design-cn.md                 #   design document
│   ├── i18n/                        #   READMEs and localised diagrams for 13 languages
│   ├── pet.svg                      #   project mascot Etchy
│   ├── architecture.svg             #   architecture diagram
│   ├── features.svg                 #   feature design diagram
│   └── lifecycle.svg                #   lifecycle diagram
├── src/
│   ├── EtcdClient.php               # top-level facade + singleton: accessors for the eight subsystems
│   ├── Mascot.php                   # accessor for the mascot Etchy (svg / dataUri / path)
│   ├── Install.php                  # Webman plugin hook (WEBMAN_PLUGIN)
│   ├── Transport/                   # transport layer
│   │   ├── TransportInterface.php   #   abstraction: send / sendRaw / watch
│   │   ├── TransportSelector.php    #   auto / http / grpc selection
│   │   ├── HttpTransport.php        #   HTTP JSON transport (fully working)
│   │   ├── GrpcTransport.php        #   gRPC transport (unary RPCs; streaming refused with a reason)
│   │   └── GrpcStub.php             #   Grpc\BaseStub subclass (separate file, not loaded when the extension is missing)
│   ├── Kv/KvClient.php              # KV read/write / prefix scan / transactions / compaction
│   ├── Watch/WatchClient.php        # Watch notifications + resume after a drop
│   ├── Lease/LeaseClient.php        # Lease grant / keepAlive / revoke
│   ├── Auth/                        # authentication and authorisation
│   │   ├── AuthClient.php           #   auth switch and status
│   │   ├── UserClient.php           #   user CRUD + role binding
│   │   └── RoleClient.php           #   role CRUD + permissions
│   ├── Cluster/ClusterClient.php    # cluster membership
│   ├── Election/                    # Election (campaign / leader / observe / resign)
│   ├── Lock/LockClient.php          # Lock distributed lock (built on Election; the gateway has no /v3/lock/*)
│   ├── Maintenance/                 # operations: status / alarm / defrag / snapshot
│   ├── Exception/                   # exception hierarchy
│   ├── Support/                     # shared decoding: KeyValue / Int64, WatchHandle cancel handle
│   └── Adapter/                     # framework adapters
│       ├── Laravel/                 #   ServiceProvider + Facade
│       ├── Hyperf/                  #   ConfigProvider
│       ├── ThinkPHP/                #   Service + Facade
│       ├── Yii/                     #   Component + Bootstrap
│       └── Yii3/                    #   config-plugin (params + di)
└── tests/
    ├── Unit/                        # unit tests (per client / transport / adapter / message class)
    ├── transport_test.php           # integration tests (against a real etcd)
    └── Support/                     # FakeTransport, PSR HTTP stubs
```

## Tests

```bash
composer install
vendor/bin/phpunit --no-coverage tests/Unit     # unit tests (in-memory stubs, 277 tests / 1141 assertions)

# integration: the suite brings its own fake gateway that mirrors the real one (chunked framing + {"result":…} envelope + int64 as strings)
php -d zend.assertions=1 -d assert.exception=1 tests/transport_test.php
```

The suite currently has 277 unit tests / 1141 assertions and 41 integration cases; all pass on PHP 8.5.6 and 8.6.1 (8.6 shows only one deprecation notice from `google/protobuf` itself).

**Verifying against a real cluster (recommended):** give the same suite a live etcd address — it runs the same cases and asserts that the fake gateway and the real one agree (framing, envelope, int64 encoding):

```bash
docker run -d --name etcd -p 2379:2379 quay.io/coreos/etcd:v3.5.17 \
  /usr/local/bin/etcd --name n1 --data-dir /d \
  --listen-client-urls http://0.0.0.0:2379 --advertise-client-urls http://127.0.0.1:2379 \
  --listen-peer-urls http://0.0.0.0:2380 --initial-advertise-peer-urls http://127.0.0.1:2380 \
  --initial-cluster n1=http://127.0.0.1:2380

ETCD_REAL=127.0.0.1:2379 php -d zend.assertions=1 -d assert.exception=1 tests/transport_test.php
```

> Why it is worth doing: this project once shipped a batch of defects (watch completely dead, nine zero-argument
> methods returning 400, keepAlive always throwing) while 40+ tests were green — the fixture and the real gateway
> differed in **both framing and envelope**. Those are fixed, and this differential mode is what stops the same class of bug from slipping through again.

Documentation and diagrams are kept consistent by scripts too:

```bash
python3 scripts/i18n/check_translations.py      # 13 translations: switcher, links, catalog, fence structure
python3 scripts/i18n/build_diagrams.py --check --all   # diagrams in 13 languages: every string measured
python3 scripts/i18n/sync_zh_readme.py --check  # zh copy in sync with the root README
```

CI (`.github/workflows/ci.yml`) runs all of the above: unit tests on PHP 8.2–8.6, a syntax floor on PHP 8.0/8.1, the integration suite (including the differential run against a real etcd in a service container), and those three documentation checks.

## Architecture and design diagrams

Three diagrams, organised as structure → capabilities → timing. Click any of them for the full-size file:

| Diagram | Question it answers | File |
|---------|--------------------|------|
| Architecture | which layers exist, which way dependencies point, how errors branch | [`diagrams/en/architecture.svg`](diagrams/en/architecture.svg) |
| Feature design | which methods each subsystem offers, and its behavioural contracts | [`diagrams/en/features.svg`](diagrams/en/features.svg) |
| Lifecycle | how one request / one watch / one lease plays out | [`diagrams/en/lifecycle.svg`](diagrams/en/lifecycle.svg) |

### Architecture

![Architecture diagram](diagrams/en/architecture.svg)

### Feature design

![Feature design diagram](diagrams/en/features.svg)

### Lifecycle

![Lifecycle diagram](diagrams/en/lifecycle.svg)

### Using Etchy in your code

The artwork ships with the package; `Mascot` is the only accessor, so an admin panel or status page does not need its own copy:

```php
use Erikwang2013\Etcd\Mascot;

echo Mascot::svg();                                          // raw SVG, inline it
echo '<img src="' . Mascot::dataUri() . '" alt="Etchy">';    // data URI, no web root needed
copy(Mascot::path(), __DIR__ . '/public/etcd.svg');          // or copy it where you serve assets
```

On Laravel you can publish it into `public/`:

```bash
php artisan vendor:publish --tag=etcd-assets
# → public/vendor/etcd/pet.svg
```

## Support this project

<p align="center">
  <table>
    <tr>
      <td align="center"><b>WeChat</b></td>
      <td align="center"><b>Alipay</b></td>
    </tr>
    <tr>
      <td align="center"><img src="../weixinpay.png" alt="WeChat Pay" width="130" height="130" /></td>
      <td align="center"><img src="../alipay.png" alt="Alipay" width="130" height="130" /></td>
    </tr>
  </table>
</p>

---

## License

MIT — Copyright (c) 2026 [erik](https://erik.xyz) <erik@erik.xyz>
