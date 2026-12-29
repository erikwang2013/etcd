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
  <img src="../pet.svg" alt="Талисман проекта Etchy" width="200" />
</p>

<p align="center">
  <b>Etchy</b> · слонёнок с трёхузловым кластером Raft на голове и <code>k/v</code> с <code>rev</code> на кончике хобота ——<br/>
  он бережёт ваши конфиги и Lease: оборвалась связь — переподключится, истёк срок — уберёт за собой.
</p>

PHP-клиент etcd v3 — двухрежимный транспорт (HTTP со всеми возможностями / gRPC для унарных RPC), покрывает весь API etcd v3 (KV / Watch / Lease / Auth / Cluster / Maintenance / Election / Lock), из коробки работает с **Laravel / Hyperf / ThinkPHP / Webman / Yii2 / Yii3**.

## Требования

- PHP >= 8.0 (проверено на PHP 8.5/8.6)
- сервер etcd v3.x
- Достаточно одного HTTP-пути: ext-curl, потоковая обёртка PHP (allow_url_fopen) или свой клиент PSR-18 — выбирается автоматически, при отсутствии всех выдаётся понятная ошибка

## Установка

```bash
composer require erikwang2013/etcd
```

### Чистый PHP (без фреймворка)

Не нужны ни фреймворк, ни реализация PSR-18, ни ext-curl: если ext-curl загружен, используется он, иначе клиент автоматически переходит на потоковую обёртку PHP.

```php
<?php
require __DIR__ . '/vendor/autoload.php';   // ваш autoload

use Erikwang2013\Etcd\EtcdClient;

$etcd = new EtcdClient(['endpoints' => ['127.0.0.1:2379']]);

$etcd->kv()->put('/app/config', '{"debug":true}');
echo $etcd->kv()->getOrFail('/app/config')['value'], "\n";

// какой путь используется сейчас: curl / stream / none
var_dump(Erikwang2013\Etcd\Transport\HttpTransport::detectDriver());
```

Принудительно задать путь: `'driver' => 'stream'` (по умолчанию `auto`). Если недоступны все три, запрос выбрасывает перехватываемый `ConnectionException` с подсказкой, что включить.

## Быстрый старт

```php
use Erikwang2013\Etcd\EtcdClient;

$etcd = new EtcdClient(['endpoints' => ['127.0.0.1:2379']]);

// запись
$etcd->kv()->put('/app/config', '{"debug":true}');

// чтение
$result = $etcd->kv()->get('/app/config');
print_r($result['kvs'][0]);  // ['key' => '/app/config', 'value' => '{"debug":true}', ...]

// если ключ не найден — исключение
$kv = $etcd->kv()->getOrFail('/app/config');

// сканирование по префиксу
$all = $etcd->kv()->getByPrefix('/app/');
echo "всего {$all['count']} записей\n";

// удаление
$etcd->kv()->delete('/app/config');
$etcd->kv()->deleteByPrefix('/cache/');

// запись с арендой (удаляется автоматически через 60 с)
$lease = $etcd->lease()->grant(60);
$etcd->kv()->put('/session/123', 'active', ['lease' => $lease['ID']]);

// продление
$etcd->lease()->keepAlive($lease['ID']);
```

## Конфигурация

```php
$etcd = new EtcdClient([
    'endpoints' => ['192.168.1.10:2379', '192.168.1.11:2379'],  // несколько узлов
    'transport' => 'auto',  // auto (по умолчанию) | http | grpc
    'driver'    => 'auto',  // auto (по умолчанию) | curl | stream
    'scheme'    => 'http',  // http (по умолчанию) | https
    'timeout'   => 5.0,     // секунды
    'retry'     => 3,       // число повторов при сбое подключения
    'auth'      => [        // необязательно; для обмена учётных данных на token нужен https
        'user'     => 'root',
        'password' => 'secret',
    ],
]);
```

### Переменные окружения

Если конфиг не передан, переменные окружения читаются автоматически:

| Переменная | По умолчанию | Описание |
|------|--------|------|
| `ETCD_ENDPOINTS` | `127.0.0.1:2379` | Адреса нескольких узлов через запятую |
| `ETCD_TRANSPORT` | `auto` | auto / http / grpc |
| `ETCD_TIMEOUT` | `5.0` | Таймаут запроса (секунды) |
| `ETCD_SCHEME` | `http` | http / https |
| `ETCD_RETRY` | `2` | Число повторов подключения |
| `ETCD_DRIVER` | `auto` | путь HTTP: auto / curl / stream |
| `ETCD_USER` | — | Имя пользователя etcd |
| `ETCD_PASSWORD` | — | Пароль etcd |

## Справочник API

### KV — операции с ключами

```php
// запись
$etcd->kv()->put('key', 'value', [
    'lease'       => 12345,    // ID привязанной аренды
    'prevKv'      => true,     // вернуть значение до записи
    'ignoreValue' => false,
    'ignoreLease' => false,
]);

// чтение одного ключа
$etcd->kv()->get('/exact/key');

// не найдено — исключение
$kv = $etcd->kv()->getOrFail('/exact/key');

// сканирование по префиксу
$etcd->kv()->getByPrefix('/prefix/');

// запрос диапазона (все параметры)
$etcd->kv()->get('/start', [
    'rangeEnd'    => '/startz',      // key конца диапазона
    'limit'       => 100,             // максимум записей в ответе
    'revision'    => 42,              // номер версии снимка
    'sortOrder'   => 'ascend',        // none | ascend | descend
    'sortTarget'  => 'key',           // key | version | create | mod | value
    'serializable'=> true,            // пропустить консенсус Raft (быстрее, может устареть)
    'keysOnly'    => true,            // вернуть только key, без value
    'countOnly'   => false,           // вернуть только количество
    'minModRevision'    => 100,       // только key, изменённые с этой ревизии
    'maxModRevision'    => 200,
    'minCreateRevision' => 100,       // фильтр по ревизии создания
    'maxCreateRevision' => 200,
]);

// удаление
$etcd->kv()->delete('/key');
$etcd->kv()->deleteByPrefix('/prefix/');
$etcd->kv()->delete('/key', ['prevKv' => true]);  // заодно вернуть удалённое значение

// транзакция (атомарный CAS)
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

// вложенная транзакция: в ветке может быть ещё одна транзакция
$etcd->kv()->txn(
    compare: [['result' => 0, 'target' => 3, 'key' => '/lock', 'value' => 'free']],
    success: [[
        'request_put' => ['key' => '/lock', 'value' => 'mine'],
        'request_txn' => [                       // внутренняя транзакция
            'compare' => [['result' => 0, 'target' => 1, 'key' => '/lock', 'create_revision' => 0]],
            'success' => [['request_put' => ['key' => '/log', 'value' => 'acquired']]],
            'failure' => [],
        ],
    ]],
    failure: []
);

// сжатие истории версий (освобождает место)
$etcd->kv()->compact(1000);
```

**Константы цели сравнения (target):** `0`=VERSION, `1`=CREATE, `2`=MOD, `3`=VALUE, `4`=LEASE  
**Константы результата сравнения (result):** `0`=EQUAL, `1`=GREATER, `2`=LESS, `3`=NOT_EQUAL

### Watch — отслеживание изменений

```php
// подписка на один key (блокирующий режим; лучше в корутине или отдельном процессе)
$etcd->watch()->watch('/config/key', function (array $events) {
    foreach ($events as $event) {
        // $event: ['type' => 'PUT'|'DELETE', 'kv' => [...], 'prev_kv' => [...]|null]
        echo "{$event['type']} {$event['kv']['key']} = {$event['kv']['value']}\n";
    }
});

// подписка на изменения всех key под префиксом
$etcd->watch()->watchPrefix('/config/', $callback, [
    'startRevision' => 100,       // начать с указанной версии
    'prevKv'        => true,      // событие DELETE вернёт прежнее значение
    'progressNotify'=> true,      // периодически шлёт пустые события (пульс)
]);
```

**Остановка наблюдения:** `watch()` блокируется навсегда — передайте ему `WatchHandle`, и его можно остановить извне (обычная потребность долгоживущего процесса, завершающегося по SIGTERM):

```php
use Erikwang2013\Etcd\Support\WatchHandle;

$handle = new WatchHandle();
pcntl_async_signals(true);
pcntl_signal(SIGTERM, fn() => $handle->cancel());

$etcd->watch()->watchPrefix('/config/', $onEvent, ['handle' => $handle]);
```

После `cancel()` `watch()` **возвращает управление нормально** (исключения нет, catch не нужен). Даже на простаивающем key он выходит примерно за секунду — драйвер curl замечает это по периодическому колбэку cURL, драйвер stream — по циклу простоя с таймаутом чтения 200 мс.

**Переподключение:** при обрыве соединения Watch переподписывается с `lastRevision + 1` (`start_revision` — **включающая** граница, поэтому возобновление с прежнего значения проиграло бы последнее событие). При отказе узла события не теряются и не дублируются.

**Политика повторов:** повторяются только сбои, доказывающие, что соединение вообще не было установлено (отказ в соединении / сбой DNS), а RPC только для чтения (range, status, memberlist и т. п.) дополнительно терпят 5xx и таймауты. Запись при 5xx или таймауте чтения **не** повторяется — запрос мог уже примениться, а повтор применит CAS дважды или даже даст «уверенно неверный ответ» (повтор увидит результат своей первой записи и сообщит, что CAS не прошёл, хотя на самом деле он выиграл).

### Lease — аренда

```php
// создание аренды
$lease = $etcd->lease()->grant(300);             // TTL 300 секунд
$lease = $etcd->lease()->grant(300, 99999);      // задать ID аренды

// продление (однократное)
$result = $etcd->lease()->keepAlive($lease['ID']);
echo "TTL осталось: {$result['TTL']} с";

// состояние аренды
$info = $etcd->lease()->timeToLive($lease['ID']);
$info = $etcd->lease()->timeToLive($lease['ID'], true);  // со списком привязанных key

// список всех активных аренд
$leases = $etcd->lease()->list();

// отзыв аренды (все привязанные key удаляются сразу)
$etcd->lease()->revoke($lease['ID']);
```

**Типичный сценарий:** при регистрации сервиса создаётся Lease и пишется key, по таймеру вызывается `keepAlive()` для продления; после остановки сервиса Lease истекает и всё убирается автоматически.

### Auth — аутентификация и права

```php
$auth = $etcd->auth();

// === управление пользователями ===
$auth->user()->add('alice', 'password123');          // создать пользователя
$auth->user()->get('alice');                         // пользователь и его роли
$auth->user()->list();                               // все пользователи
$auth->user()->changePassword('alice', 'newpass');    // смена пароля
$auth->user()->grantRole('alice', 'admin');          // выдать роль
$auth->user()->revokeRole('alice', 'admin');         // отозвать роль
$auth->user()->delete('alice');                      // удалить пользователя

// === управление ролями ===
$auth->role()->add('reader');                        // создать роль
$auth->role()->get('reader');                        // права роли
$auth->role()->list();                               // все роли

// выдача прав (permType: 0=READ, 1=WRITE, 2=READWRITE)
$auth->role()->grantPermission('reader', 0, '/data/', '/data0');   // право чтения для префикса /data/
$auth->role()->grantPermission('writer', 2, '/data/', '/data0');   // право чтения и записи
$auth->role()->revokePermission('reader', '/data/', '/data0');     // отозвать права
$auth->role()->delete('reader');

// === включение и выключение auth ===
$auth->enable();           // включить auth
$auth->disable();          // выключить auth
$status = $auth->status(); // ['enabled' => true, 'authRevision' => 5]
```

**Как происходит аутентификация:** etcd v3 не принимает HTTP Basic — он требует сначала обменять учётные данные на token (`POST /v3/auth/authenticate`), а затем отправлять token как есть: `Authorization: <token>` (префикс `Bearer` тоже отклоняется). Если заданы `auth.user` / `auth.password`, клиент делает это **автоматически** и кэширует token, а при 401 один раз аутентифицируется заново — вызывать вручную не нужно. Можно обменять и самому:

```php
$token = $etcd->auth()->authenticate('root', 'secret');  // полученный token переиспользуется в последующих запросах
```

Для отправки учётных данных нужен `scheme => 'https'`: при обычном http конструктор сразу откажет (чтобы пароль не уходил в открытом виде).

### Cluster — управление кластером

```php
// члены кластера
$members = $etcd->cluster()->memberList();

// добавить член
$etcd->cluster()->memberAdd(['http://node3:2380']);        // добавить Voting-член
$etcd->cluster()->memberAdd(['http://node4:2380'], true);  // добавить Learner-член

// изменить peer URL члена
$etcd->cluster()->memberUpdate(123456, ['http://newnode:2380']);

// повысить Learner до Voter
$etcd->cluster()->memberPromote(789012);

// удалить член
$etcd->cluster()->memberRemove(345678);
```

### Election — выборы лидера

```php
// участие: сначала берём аренду, потом выдвигаемся; возврат только после победы, проигравшие ждут (ограничение — $timeout)
$lease  = $etcd->lease()->grant(30);
$leader = $etcd->election()->campaign('/my-election', 'node-a', $lease['ID'], 5.0);
// → ['name' => ..., 'key' => ..., 'rev' => ..., 'lease' => ...]

// текущий leader (null, если никто не избран)
$current = $etcd->election()->leader('/my-election');

// уступить
$etcd->election()->resign($leader);
```

На HTTP-шлюзе `campaign()` — это **буферизованный ответ**: он не вернётся до победы, поэтому ограничивайте ожидание через `$timeout`. Для длительного отслеживания смены leader используйте `observe()`.

**Внимание (измеренная тихая ловушка):** `proclaim()` / `resign()` требуют **полного массива-описания leader** (name, key и rev — все три). Если чего-то не хватает, etcd вернёт **HTTP 200 и не сделает ничего** — выглядит как успешное освобождение, а leader на месте. Поэтому оба метода проверяют описание перед отправкой и бросают исключение при неполном. Всегда используйте значения, возвращённые `campaign()` / `leader()`, и не собирайте их вручную.

**Прочее измеренное поведение:** кампания, сорвавшаяся в середине запроса, **отзывается** сервером (поэтому таймаут `acquire()` может безопасно сообщить о неудаче, не превращаясь в «скрытого держателя»); когда никто не избран, `leader()` возвращает `null` (сервер отвечает 500 `election: no leader` — это нормальное состояние, а не ошибка).

### Lock — распределённая блокировка

```php
$lock = $etcd->lock()->acquire('/my-lock', ttl: 30, timeout: 5.0);
// ... критическая секция ...
$etcd->lock()->release($lock);
```

**Это клиентская реализация поверх Election, а не серверная блокировка.** HTTP-шлюз etcd 3.5 **не предоставляет** `/v3/lock/*` (измерено: 404), поэтому взаимное исключение обеспечивают «кампания Election + аренда» — тот же подход, что в Go-пакете `concurrency` самого etcd. Если держателя убили через `SIGKILL`, блокировка снимается автоматически по истечении аренды, без ручной очистки.

### Maintenance — обслуживание

```php
// состояние узла
$status = $etcd->maintenance()->status();
// ['version' => '3.5.0', 'dbSize' => 24576, 'leader' => 123, 'raftIndex' => 1000, ...]

// управление тревогами
$alarms = $etcd->maintenance()->alarm();                    // посмотреть тревоги
$etcd->maintenance()->alarm(action: 2, alarm: 1, memberID: $alarms['alarms'][0]['memberID']);           // снять тревогу NOSPACE

// дефрагментация (возвращает место)
$etcd->maintenance()->defragment();

// проверка хеша KV
$hash = $etcd->maintenance()->hash();

// снимок (бинарные данные, можно писать в файл)
$snapshot = $etcd->maintenance()->snapshot();
file_put_contents('/backup/etcd-snapshot.db', $snapshot);

// для большой БД — потоковая запись на диск: не читать всю базу в память
$bytes = $etcd->maintenance()->snapshotTo('/backup/etcd-snapshot.db');
// сначала пишется временный файл, а переименование — только после проверки sha256-дайджеста
// в последних 32 байтах, поэтому прерванная запись не оставит файл, похожий на бэкап; возвращает число записанных байт.
```

## Режимы транспорта

| Режим | Состояние | Зависимости | Когда применять |
|------|------|------|---------|
| **HTTP** | готов | ext-curl / streams / PSR-18 (любой) | без расширений, доступен сразу |
| **gRPC** | унарные RPC | ext-grpc + grpc/grpc + сгенерированные protobuf-сообщения | высокая скорость; стриминг и Election — только через HTTP |
| **auto** | по умолчанию | — | сейчас совпадает с `http` (см. ниже) |

`auto` равнозначен `http`: gRPC сейчас покрывает только унарные RPC — потоковые вызовы вроде watch / snapshot и Election по-прежнему идут через HTTP, поэтому автоматическое переключение молча лишило бы половины возможностей тех, у кого расширение установлено. Выбрать его можно лишь явно: `'transport' => 'grpc'`.

**Текущее состояние gRPC-транспорта (обратите внимание):**
- **Реализовано**: унарные RPC (`send()`) — классы сообщений сгенерированы `protoc` из `rpc.proto` etcd v3.5; тело запроса собирается из типизированных сообщений, а имена и типы полей гарантирует proto.
- **Не реализовано**: потоковые вызовы вроде watch и snapshot, а также `/v3/election/*` (это другой proto, `v3electionpb`) — такие пути **отклоняются по имени** с объяснением причины, без молчаливого отказа.
- **Нет сквозной проверки**: в среде разработки этого проекта нет `ext-grpc`, поэтому открытие канала, metadata с учётными данными, `_simpleRequest`, таймауты и отображение кодов состояния **написаны вручную по образцу вывода grpc_php_plugin и ни разу не проверялись реальным вызовом**. Генерация сообщений и сборка запросов покрыты тестами, сетевой обмен — нет. Если собираетесь использовать gRPC, проверьте всё сами перед продакшеном.

### Ручная настройка HTTP-клиента PSR-18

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

## Интеграция с фреймворками

### Laravel

Работает сразу после установки. `extra.laravel` в composer.json автоматически обнаруживает ServiceProvider и Facade.

```php
// через Facade
use Etcd;
Etcd::kv()->put('/foo', 'bar');
$val = Etcd::kv()->get('/foo');

// через внедрение зависимостей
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

Публикация файла конфигурации:

```bash
php artisan vendor:publish --tag=etcd-config
# → config/etcd.php
```

Конфигурация `.env`:

```env
ETCD_ENDPOINTS=10.0.0.1:2379,10.0.0.2:2379
ETCD_USER=root
ETCD_PASSWORD=secret
```

### Hyperf

Работает сразу после установки. Hyperf сам обнаруживает `ConfigProvider`.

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

// или сразу make
$etcd = make(EtcdClient::class);
```

Публикация конфига:

```bash
php bin/hyperf.php vendor:publish erikwang2013/etcd
# → config/autoload/etcd.php
```

### ThinkPHP

1. После установки зарегистрируйте сервис в `app/service.php`:

```php
return [
    Erikwang2013\Etcd\Adapter\ThinkPHP\Service::class,
];
```

2. Создайте файл конфигурации `config/etcd.php`.

Использование:

Проверено на ThinkPHP 8.1: `php think service:discover` завершается без ошибок, а контейнер разрешает `'etcd'` и `EtcdClient::class` в один и тот же экземпляр клиента.

```php
// через Facade
use Erikwang2013\Etcd\Adapter\ThinkPHP\Facade;
Facade::kv()->put('/key', 'value');

// через контейнер
app('etcd')->kv()->get('/key');
```

### Webman

Работает сразу после установки, дополнительная настройка не нужна.

```php
use Erikwang2013\Etcd\EtcdClient;

$etcd = EtcdClient::instance();
$etcd->kv()->put('/key', 'value');
```

Если нужен свой конфиг, отредактируйте `plugin/erikwang2013/etcd/config/etcd.php`.

### Yii2

Работает сразу после установки. Зарегистрируйте компонент в конфигурации приложения: `extra.bootstrap` привязывает `EtcdClient` к DI-контейнеру, поэтому и внедрение через конструктор получает тот же экземпляр, что и компонент (при установке с `--no-plugins` добавьте `Erikwang2013\Etcd\Adapter\Yii\Bootstrap::class` в массив `bootstrap`).

```php
// config/web.php
return [
    'components' => [
        'etcd' => [
            'class'   => Erikwang2013\Etcd\Adapter\Yii\Component::class,
            'options' => [                          // если опустить — берутся переменные окружения ETCD_*
                'endpoints' => ['10.0.0.1:2379'],
                'timeout'   => 3.0,
            ],
        ],
    ],
];
```

```php
use Erikwang2013\Etcd\EtcdClient;

// через компонент
Yii::$app->etcd->kv()->put('/key', 'value');
$val = Yii::$app->etcd->kv()->get('/key');

// через внедрение зависимости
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

Работает сразу после установки. yiisoft/config вливает объявленный в пакете `config-plugin` в группы `params` и `di`, и `EtcdClient` оказывается в контейнере (yiisoft/di хранит только общие экземпляры — при любом внедрении это один и тот же клиент).

```php
// config/common/params.php — не указывать → значения по умолчанию из config/etcd.php (переменные ETCD_*);
// если указали — ключ заменяется целиком, перечислите все нужные поля
return [
    'erikwang2013/etcd' => [
        'endpoints' => ['10.0.0.1:2379'],
        'timeout'   => 3.0,
    ],
];
```

```php
use Erikwang2013\Etcd\EtcdClient;

// любой action / service: достаточно внедрения из контейнера
class MyService
{
    public function __construct(private EtcdClient $etcd) {}

    public function work(): void
    {
        $this->etcd->kv()->put('/key', 'value');
    }
}
```

## Обработка исключений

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
    // узел etcd недоступен (сеть, падение)
} catch (AuthException $e) {
    // ошибка аутентификации (неверный логин или пароль)
} catch (KeyNotFoundException $e) {
    // при getOrFail() ключа нет
} catch (EtcdException $e) {
    // прочие ошибки сервера etcd
}
```

## Структура проекта

```
erikwang2013/etcd/
├── composer.json                    # описание пакета: автозагрузка PSR-4 + автообнаружение Laravel / Hyperf / Yii2 / Yii3
├── phpunit.xml.dist                 # конфиг PHPUnit (набор unit)
├── protos/                          # upstream-proto etcd v3.5 + скрипт генерации + сгенерированный код (для gRPC)
├── .github/workflows/ci.yml         # гейт перед слиянием: матрица unit-тестов / порог синтаксиса / интеграция / документация i18n
├── config/etcd.php                  # конфиг по умолчанию для публикации (читает переменные ETCD_*)
├── .github/workflows/release.yml    # автотег и публикация при push в main
├── scripts/i18n/                    #   инструменты документации: каталоги, сборка схем, проверка переводов
├── docs/                            # документация и схемы
│   ├── design-cn.md                 #   документ с дизайном
│   ├── i18n/                        #   README и локализованные схемы на 13 языках
│   ├── pet.svg                      #   талисман проекта Etchy
│   ├── architecture.svg             #   схема архитектуры
│   ├── features.svg                 #   схема функционального дизайна
│   └── lifecycle.svg                #   схема жизненного цикла
├── src/
│   ├── EtcdClient.php               # верхний фасад + синглтон: доступ к восьми подсистемам
│   ├── Mascot.php                   # точка доступа к талисману Etchy (svg / dataUri / path)
│   ├── Install.php                  # хук плагина Webman (WEBMAN_PLUGIN)
│   ├── Transport/                   # транспортный слой
│   │   ├── TransportInterface.php   #   абстракция транспорта: send / sendRaw / watch
│   │   ├── TransportSelector.php    #   автовыбор auto / http / grpc
│   │   ├── HttpTransport.php        #   транспорт HTTP JSON (полностью готов)
│   │   ├── GrpcTransport.php        #   транспорт gRPC (унарные RPC; стриминг отклоняется с пояснением)
│   │   └── GrpcStub.php             #   подкласс Grpc\BaseStub (отдельный файл, не загружается без расширения)
│   ├── Kv/KvClient.php              # чтение и запись KV / скан по префиксу / транзакции / сжатие
│   ├── Watch/WatchClient.php        # отслеживание изменений Watch + возобновление после обрыва
│   ├── Lease/LeaseClient.php        # аренда Lease: grant / keepAlive / revoke
│   ├── Auth/                        # аутентификация и права Auth
│   │   ├── AuthClient.php           #   включение и состояние auth
│   │   ├── UserClient.php           #   CRUD пользователей + привязка ролей
│   │   └── RoleClient.php           #   CRUD ролей + права
│   ├── Cluster/ClusterClient.php    # управление членами кластера Cluster
│   ├── Election/                    # Election — выборы (campaign / leader / observe / resign)
│   ├── Lock/LockClient.php          # Lock — распределённая блокировка (поверх Election; в шлюзе нет /v3/lock/*)
│   ├── Maintenance/                 # обслуживание Maintenance: status / alarm / defrag / snapshot
│   ├── Exception/                   # иерархия исключений
│   ├── Support/                     # общее декодирование KeyValue / Int64, дескриптор отмены WatchHandle
│   └── Adapter/                     # адаптеры фреймворков
│       ├── Laravel/                 #   ServiceProvider + Facade
│       ├── Hyperf/                  #   ConfigProvider
│       ├── ThinkPHP/                #   Service + Facade
│       ├── Yii/                     #   Component + Bootstrap
│       └── Yii3/                    #   config-plugin (params + di)
└── tests/
    ├── Unit/                        # unit-тесты (по клиентам / транспорту / адаптерам / классам сообщений)
    ├── transport_test.php           # интеграционные тесты (против настоящего etcd)
    └── Support/                     # FakeTransport, HTTP-стабы PSR
```

## Тесты

```bash
composer install
vendor/bin/phpunit --no-coverage tests/Unit     # модульные тесты (стабы в памяти, 277 тестов / 1141 утверждение)

# интеграционные: у набора есть собственный шлюз-двойник, повторяющий настоящий (chunked-разбиение + конверт {"result":…} + int64 строками)
php -d zend.assertions=1 -d assert.exception=1 tests/transport_test.php
```

Сейчас в наборе 277 модульных тестов / 1141 утверждение и 41 интеграционный случай; все проходят на PHP 8.5.6 и 8.6.1 (на 8.6 — только одно предупреждение об устаревании от самого `google/protobuf`).

**Проверка на реальном кластере (рекомендуется):** дайте тому же набору адрес живого etcd — он выполнит те же случаи и проверит, что двойник и настоящий шлюз совпадают (разбиение, конверт, кодирование int64):

```bash
docker run -d --name etcd -p 2379:2379 quay.io/coreos/etcd:v3.5.17 \
  /usr/local/bin/etcd --name n1 --data-dir /d \
  --listen-client-urls http://0.0.0.0:2379 --advertise-client-urls http://127.0.0.1:2379 \
  --listen-peer-urls http://0.0.0.0:2380 --initial-advertise-peer-urls http://127.0.0.1:2380 \
  --initial-cluster n1=http://127.0.0.1:2380

ETCD_REAL=127.0.0.1:2379 php -d zend.assertions=1 -d assert.exception=1 tests/transport_test.php
```

> Зачем это стоит делать: в проекте когда-то жил набор дефектов (watch не работал вовсе, девять методов
> без аргументов отдавали 400, keepAlive всегда бросал исключение) при 40+ зелёных тестах — двойник и
> настоящий шлюз различались **и в разбиении, и в конверте**. Их исправили, и этот режим не даёт классу ошибок вернуться.

Согласованность документации и схем тоже держат скрипты:

```bash
python3 scripts/i18n/check_translations.py      # 13 переводов: переключатель, ссылки, каталог, структура блоков
python3 scripts/i18n/build_diagrams.py --check --all   # схемы на 13 языках: каждая строка измерена
python3 scripts/i18n/sync_zh_readme.py --check  # копия zh синхронна с корневым README
```

CI (`.github/workflows/ci.yml`) запускает всё перечисленное: модульные тесты на PHP 8.2–8.6, синтаксический порог на PHP 8.0/8.1, интеграционный набор (включая дифференциальный прогон против настоящего etcd в сервис-контейнере) и три проверки документации.

## Архитектура и схемы

Три схемы выстроены как «структура → возможности → сценарии», каждую можно открыть отдельно:

| Схема | На какой вопрос отвечает | Файл |
|----|-----------|------|
| Архитектура | на какие слои делится, куда направлены зависимости, как делятся ошибки | [`docs/architecture.svg`](diagrams/ru/architecture.svg) |
| Функциональная схема | какие методы даёт каждая подсистема и какие у них контракты | [`docs/features.svg`](diagrams/ru/features.svg) |
| Жизненный цикл | как проходит один запрос / один Watch / один Lease | [`docs/lifecycle.svg`](diagrams/ru/lifecycle.svg) |

### Архитектура

![Схема архитектуры](diagrams/ru/architecture.svg)

### Функциональная схема

![Схема функционального дизайна](diagrams/ru/features.svg)

### Жизненный цикл

![Схема жизненного цикла](diagrams/ru/lifecycle.svg)

### Использование Etchy в коде

Графика поставляется вместе с пакетом, `Mascot` — единственная точка входа: для админ-панели или страницы статуса не нужно копировать файлы себе.

```php
use Erikwang2013\Etcd\Mascot;

echo Mascot::svg();                                          // исходник SVG, вставляется инлайном
echo '<img src="' . Mascot::dataUri() . '" alt="Etchy">';    // data URI, не зависит от web-каталога
copy(Mascot::path(), __DIR__ . '/public/etcd.svg');          // или положить в статический каталог
```

В Laravel можно опубликовать прямо в `public/`:

```bash
php artisan vendor:publish --tag=etcd-assets
# → public/vendor/etcd/pet.svg
```

## Поддержать проект

<p align="center">
  <table>
    <tr>
      <td align="center"><b>微信 / WeChat</b></td>
      <td align="center"><b>支付宝 / Alipay</b></td>
    </tr>
    <tr>
      <td align="center"><img src="../weixinpay.png" alt="微信支付" width="130" height="130" /></td>
      <td align="center"><img src="../alipay.png" alt="支付宝" width="130" height="130" /></td>
    </tr>
  </table>
</p>

---

## License

MIT — Copyright (c) 2026 [erik](https://erik.xyz) <erik@erik.xyz>
