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
  <img src="../pet.svg" alt="حيوان المشروع Etchy" width="200" />
</p>

<p align="center">
  <b>Etchy</b> · فيل صغير يحمل على رأسه عنقود Raft من ثلاث عُقد، ويتدلّى من طرف خرطومه <code>k/v</code> و<code>rev</code> ——<br/>
  يحرس إعداداتك وعقودك: إن انقطع الاتصال أعاد الاتصال بنفسه، وإن انتهى العقد نظّف نفسه.
</p>

عميل etcd v3 للغة PHP —— نقل بوضعين (HTTP بكامل الميزات / gRPC لطلبات RPC الأحادية)، يغطي كامل واجهات etcd v3 (KV / Watch / Lease / Auth / Cluster / Maintenance / Election / Lock)، وجاهز للاستخدام مباشرة مع **Laravel / Hyperf / ThinkPHP / Webman / Yii2 / Yii3**.

## المتطلبات

- PHP >= 8.0 (مُختبر على PHP 8.5/8.6)
- خادم etcd v3.x
- يكفي أحد مسارات HTTP: ext-curl أو غلاف التدفقات في PHP (allow_url_fopen) أو عميل PSR-18 خاص بك — يُختار تلقائيًا، مع رسالة واضحة عند عدم توفر أي منها

## التثبيت

```bash
composer require erikwang2013/etcd
```

### PHP الخام (بدون إطار عمل)

لا حاجة إلى إطار عمل ولا إلى تطبيق PSR-18 ولا إلى ext-curl — يُستخدم ext-curl عند تحميله، وإلا يتحول العميل تلقائيًا إلى غلاف التدفقات في PHP.

```php
<?php
require __DIR__ . '/vendor/autoload.php';   // مسار autoload الخاص بك

use Erikwang2013\Etcd\EtcdClient;

$etcd = new EtcdClient(['endpoints' => ['127.0.0.1:2379']]);

$etcd->kv()->put('/app/config', '{"debug":true}');
echo $etcd->kv()->getOrFail('/app/config')['value'], "\n";

// المسار المستخدم فعليًا: curl / stream / none
var_dump(Erikwang2013\Etcd\Transport\HttpTransport::detectDriver());
```

لفرض مسار معيّن استخدم `'driver' => 'stream'` (الافتراضي `auto`). وإذا لم يتوفر أي من الثلاثة، يرفع الطلب استثناء `ConnectionException` يمكن التقاطه ويوضح ما يجب تمكينه.

## البدء السريع

```php
use Erikwang2013\Etcd\EtcdClient;

$etcd = new EtcdClient(['endpoints' => ['127.0.0.1:2379']]);

// كتابة
$etcd->kv()->put('/app/config', '{"debug":true}');

// قراءة
$result = $etcd->kv()->get('/app/config');
print_r($result['kvs'][0]);  // ['key' => '/app/config', 'value' => '{"debug":true}', ...]

// يرفع استثناءً عند عدم العثور
$kv = $etcd->kv()->getOrFail('/app/config');

// فحص بالبادئة
$all = $etcd->kv()->getByPrefix('/app/');
echo "عدد المفاتيح: {$all['count']}\n";

// حذف
$etcd->kv()->delete('/app/config');
$etcd->kv()->deleteByPrefix('/cache/');

// كتابة مع lease (تُحذف تلقائيًا بعد 60 ثانية)
$lease = $etcd->lease()->grant(60);
$etcd->kv()->put('/session/123', 'active', ['lease' => $lease['ID']]);

// تجديد
$etcd->lease()->keepAlive($lease['ID']);
```

## الإعداد

```php
$etcd = new EtcdClient([
    'endpoints' => ['192.168.1.10:2379', '192.168.1.11:2379'],  // عُقد متعددة
    'transport' => 'auto',  // auto(افتراضي)| http | grpc
    'driver'    => 'auto',  // auto (الافتراضي) | curl | stream
    'scheme'    => 'http',  // http(افتراضي)| https
    'timeout'   => 5.0,     // ثوانٍ
    'retry'     => 3,       // عدد محاولات إعادة الاتصال
    'auth'      => [        // اختياري؛ تبديل بيانات الاعتماد بـ token يتطلب https
        'user'     => 'root',
        'password' => 'secret',
    ],
]);
```

### متغيرات البيئة

عند عدم تمرير إعدادات، تُقرأ متغيرات البيئة تلقائيًا:

| المتغير | القيمة الافتراضية | الوصف |
|------|--------|------|
| `ETCD_ENDPOINTS` | `127.0.0.1:2379` | عناوين العُقد متعددة، مفصولة بفواصل |
| `ETCD_TRANSPORT` | `auto` | auto / http / grpc |
| `ETCD_TIMEOUT` | `5.0` | مهلة الطلب (بالثواني) |
| `ETCD_SCHEME` | `http` | http / https |
| `ETCD_RETRY` | `2` | عدد محاولات إعادة الاتصال |
| `ETCD_DRIVER` | `auto` | مسار HTTP: auto / curl / stream |
| `ETCD_USER` | — | اسم مستخدم etcd |
| `ETCD_PASSWORD` | — | كلمة مرور etcd |

## مرجع API

### KV — عمليات المفاتيح والقيم

```php
// كتابة
$etcd->kv()->put('key', 'value', [
    'lease'       => 12345,    // ربط معرّف العقد
    'prevKv'      => true,     // إرجاع القيمة القديمة قبل الكتابة
    'ignoreValue' => false,
    'ignoreLease' => false,
]);

// قراءة مفتاح واحد
$etcd->kv()->get('/exact/key');

// يرفع استثناءً فور عدم العثور
$kv = $etcd->kv()->getOrFail('/exact/key');

// فحص بالبادئة
$etcd->kv()->getByPrefix('/prefix/');

// استعلام بنطاق (المعاملات الكاملة)
$etcd->kv()->get('/start', [
    'rangeEnd'    => '/startz',      // مفتاح نهاية النطاق
    'limit'       => 100,             // أقصى عدد عناصر مُرجعة
    'revision'    => 42,              // رقم إصدار اللقطة
    'sortOrder'   => 'ascend',        // none | ascend | descend
    'sortTarget'  => 'key',           // key | version | create | mod | value
    'serializable'=> true,            // تخطي توافق Raft (أسرع، وقد يكون قديمًا)
    'keysOnly'    => true,            // إرجاع المفاتيح فقط دون القيم
    'countOnly'   => false,           // إرجاع العدد فقط
    'minModRevision'    => 100,       // مفاتيح معدّلة من هذا الإصدار فصاعدًا فقط
    'maxModRevision'    => 200,
    'minCreateRevision' => 100,       // تصفية حسب إصدار الإنشاء
    'maxCreateRevision' => 200,
]);

// حذف
$etcd->kv()->delete('/key');
$etcd->kv()->deleteByPrefix('/prefix/');
$etcd->kv()->delete('/key', ['prevKv' => true]);  // إرجاع القيمة المحذوفة أيضًا

// معاملة (CAS ذرية)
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

// معاملة متداخلة: يمكن أن يحتوي الفرع على معاملة أخرى
$etcd->kv()->txn(
    compare: [['result' => 0, 'target' => 3, 'key' => '/lock', 'value' => 'free']],
    success: [[
        'request_put' => ['key' => '/lock', 'value' => 'mine'],
        'request_txn' => [                       // معاملة داخلية
            'compare' => [['result' => 0, 'target' => 1, 'key' => '/lock', 'create_revision' => 0]],
            'success' => [['request_put' => ['key' => '/log', 'value' => 'acquired']]],
            'failure' => [],
        ],
    ]],
    failure: []
);

// ضغط الإصدارات القديمة (تحرير المساحة)
$etcd->kv()->compact(1000);
```

**ثوابت هدف المقارنة (target):** `0`=VERSION, `1`=CREATE, `2`=MOD, `3`=VALUE, `4`=LEASE  
**ثوابت نتيجة المقارنة (result):** `0`=EQUAL, `1`=GREATER, `2`=LESS, `3`=NOT_EQUAL

### Watch — مراقبة التغييرات

```php
// مراقبة مفتاح واحد (وضع حاجب، يُفضَّل داخل coroutine أو عملية مستقلة)
$etcd->watch()->watch('/config/key', function (array $events) {
    foreach ($events as $event) {
        // $event: ['type' => 'PUT'|'DELETE', 'kv' => [...], 'prev_kv' => [...]|null]
        echo "{$event['type']} {$event['kv']['key']} = {$event['kv']['value']}\n";
    }
});

// مراقبة تغييرات كل المفاتيح تحت بادئة
$etcd->watch()->watchPrefix('/config/', $callback, [
    'startRevision' => 100,       // البدء من إصدار محدد
    'prevKv'        => true,      // إرجاع القيمة الأصلية في حدث DELETE
    'progressNotify'=> true,      // إرسال أحداث فارغة دوريًا (نبضة)
]);
```

**إيقاف المراقبة:** يبقى `watch()` محجوبًا دائمًا؛ مرِّر له `WatchHandle` لتوقفه من الخارج (حاجة معتادة لعملية طويلة العمر تُنهى بـSIGTERM):

```php
use Erikwang2013\Etcd\Support\WatchHandle;

$handle = new WatchHandle();
pcntl_async_signals(true);
pcntl_signal(SIGTERM, fn() => $handle->cancel());

$etcd->watch()->watchPrefix('/config/', $onEvent, ['handle' => $handle]);
```

بعد `cancel()` **يعود `watch()` بشكل طبيعي** (دون استثناء ولا حاجة إلى catch). حتى على مفتاح خامل يخرج خلال ثانية تقريبًا — سائق curl يكتشف ذلك عبر الاستدعاء الدوري في cURL، وسائق stream عبر دورة خمول بمهلة قراءة 200ms.

**إعادة الاتصال بعد الانقطاع:** عند انقطاع اتصال Watch يُعاد الاشتراك من `lastRevision + 1` (`start_revision` **شامل**، فالاستئناف بالقيمة القديمة يعيد تشغيل الحدث الأخير). وعند التبديل الاحتياطي لا تُفقد أحداث ولا تُسلَّم مرتين.

**سياسة إعادة المحاولة:** لا تُعاد إلا الأعطال التي تُثبت أن الاتصال لم يُنشأ أصلًا (رفض الاتصال / فشل DNS)، وتتحمّل استدعاءات القراءة فقط (range، status، memberlist وغيرها) إضافةً إلى ذلك 5xx والمهلات. أما عمليات الكتابة فلا تُعاد عند 5xx أو مهلة القراءة — فقد تكون نُفّذت فعلًا، وإعادة تشغيلها تُطبّق CAS مرتين، أو حتى تُعيد «إجابة واثقة لكنها خاطئة» (ترى إعادة المحاولة كتابتها الأولى فتعلن فشل CAS وقد كانت في الحقيقة هي الرابحة).

### Lease — الإيجار

```php
// إنشاء عقد
$lease = $etcd->lease()->grant(300);             // TTL مدته 300 ثانية
$lease = $etcd->lease()->grant(300, 99999);      // تحديد معرّف العقد

// تجديد (مرة واحدة)
$result = $etcd->lease()->keepAlive($lease['ID']);
echo "TTL المتبقي: {$result['TTL']} ثانية";

// عرض حالة العقد
$info = $etcd->lease()->timeToLive($lease['ID']);
$info = $etcd->lease()->timeToLive($lease['ID'], true);  // مع قائمة المفاتيح المرتبطة

// سرد كل العقود النشطة
$leases = $etcd->lease()->list();

// إلغاء العقد (تُحذف كل المفاتيح المرتبطة فورًا)
$etcd->lease()->revoke($lease['ID']);
```

**سيناريو نموذجي:** عند تسجيل خدمة، أنشئ إيجارًا واكتب المفتاح، ثم استدعِ `keepAlive()` دوريًا كنبضة تجديد؛ وبعد توقف الخدمة ينتهي الإيجار ويُنظَّف تلقائيًا.

### Auth — المصادقة والصلاحيات

```php
$auth = $etcd->auth();

// === إدارة المستخدمين ===
$auth->user()->add('alice', 'password123');          // إنشاء مستخدم
$auth->user()->get('alice');                         // عرض المستخدم وأدواره
$auth->user()->list();                               // سرد كل المستخدمين
$auth->user()->changePassword('alice', 'newpass');    // تغيير كلمة المرور
$auth->user()->grantRole('alice', 'admin');          // منح دور
$auth->user()->revokeRole('alice', 'admin');         // إلغاء دور
$auth->user()->delete('alice');                      // حذف المستخدم

// === إدارة الأدوار ===
$auth->role()->add('reader');                        // إنشاء دور
$auth->role()->get('reader');                        // عرض صلاحيات الدور
$auth->role()->list();                               // سرد كل الأدوار

// منح صلاحية (permType: 0=READ, 1=WRITE, 2=READWRITE)
$auth->role()->grantPermission('reader', 0, '/data/', '/data0');   // صلاحية قراءة على البادئة /data/
$auth->role()->grantPermission('writer', 2, '/data/', '/data0');   // صلاحية قراءة وكتابة
$auth->role()->revokePermission('reader', '/data/', '/data0');     // إلغاء الصلاحية
$auth->role()->delete('reader');

// === مفتاح المصادقة ===
$auth->enable();           // تفعيل المصادقة
$auth->disable();          // تعطيل المصادقة
$status = $auth->status(); // ['enabled' => true, 'authRevision' => 5]
```

**كيف تتم المصادقة:** لا يقبل etcd v3 بروتوكول HTTP Basic — بل يطلب أولًا تبديل بيانات الاعتماد بـ token (`POST /v3/auth/authenticate`)، ثم إرسال الـ token كما هو في `Authorization: <token>` (وتُرفض أيضًا إضافة البادئة `Bearer`). بعد ضبط `auth.user` / `auth.password` يقوم العميل بذلك **تلقائيًا** ويخزّن الـ token، ويعيد المصادقة مرة واحدة عند 401، دون أي استدعاء يدوي. ويمكنك التبديل بنفسك أيضًا:

```php
$token = $etcd->auth()->authenticate('root', 'secret');  // يُعاد استخدام الـ token الذي تم الحصول عليه في الطلبات اللاحقة
```

إرسال بيانات الاعتماد يتطلب `scheme => 'https'`: مع http المكشوف يرفض المُنشئ ذلك فورًا (حتى لا تنتقل كلمة المرور مكشوفة أبدًا).

### Cluster — إدارة العنقود

```php
// عرض أعضاء العنقود
$members = $etcd->cluster()->memberList();

// إضافة عضو
$etcd->cluster()->memberAdd(['http://node3:2380']);        // إضافة عضو Voting
$etcd->cluster()->memberAdd(['http://node4:2380'], true);  // إضافة عضو Learner

// تعديل peer URL للعضو
$etcd->cluster()->memberUpdate(123456, ['http://newnode:2380']);

// ترقية Learner إلى Voter
$etcd->cluster()->memberPromote(789012);

// إزالة عضو
$etcd->cluster()->memberRemove(345678);
```

### Election — انتخاب leader

```php
// الترشّح: خذ lease أولًا ثم ترشّح؛ لا يعود إلا عند الفوز، والخاسرون ينتظرون (بحدّ $timeout)
$lease  = $etcd->lease()->grant(30);
$leader = $etcd->election()->campaign('/my-election', 'node-a', $lease['ID'], 5.0);
// → ['name' => ..., 'key' => ..., 'rev' => ..., 'lease' => ...]

// الـleader الحالي (null إن لم يُنتخب أحد)
$current = $etcd->election()->leader('/my-election');

// التنازل
$etcd->election()->resign($leader);
```

`campaign()` على بوابة HTTP **استجابة مُخزَّنة مؤقتًا** — لا تعود قبل الفوز، لذا استخدم `$timeout` لتقييد الانتظار. ولمتابعة تغيّر الـleader على المدى الطويل استخدم `observe()`.

**تنبيه (فخ صامت مُقاس):** يحتاج `proclaim()` / `resign()` إلى **مصفوفة وصف leader كاملة** (name وkey وrev ثلاثتها). إن غاب أحدها أعاد etcd **HTTP 200 دون أن يفعل شيئًا** — يبدو كأن التحرير نجح والـleader ما زال هناك. لذلك يتحقق هذان الأسلوبان من الوصف قبل الإرسال ويرميان استثناءً إن كان ناقصًا؛ استخدم دائمًا القيم التي يعيدها `campaign()` / `leader()` ولا تُركّبها بنفسك.

**سلوكيات أخرى مُقاسة:** الترشّح الذي يفشل في منتصف الطلب **يُسحَب** من الخادم (لذا يمكن لمهلة `acquire()` أن تعلن الفشل بأمان دون أن تصبح «حائزًا خفيًا»)؛ وعندما لا يُنتخب أحد يعيد `leader()` القيمة `null` (الخادم يرد بـ500 `election: no leader`، وهي حالة طبيعية لا خطأ).

### Lock — قفل موزّع

```php
$lock = $etcd->lock()->acquire('/my-lock', ttl: 30, timeout: 5.0);
// ... القسم الحرج ...
$etcd->lock()->release($lock);
```

**هذا تنفيذ في العميل فوق Election، وليس قفلًا في الخادم.** بوابة HTTP في etcd 3.5 **لا تكشف** `/v3/lock/*` (مُقاس: 404)، لذا يأتي الاستبعاد المتبادل من «ترشّح Election + lease» — وهو نفس نهج حزمة `concurrency` بلغة Go الخاصة بـetcd. وإذا قُتل الحائز بـ`SIGKILL` يتحرر القفل تلقائيًا بعد انتهاء الـlease دون تنظيف يدوي.

### Maintenance — الصيانة

```php
// عرض حالة العقدة
$status = $etcd->maintenance()->status();
// ['version' => '3.5.0', 'dbSize' => 24576, 'leader' => 123, 'raftIndex' => 1000, ...]

// إدارة الإنذارات
$alarms = $etcd->maintenance()->alarm();                    // عرض الإنذارات
$etcd->maintenance()->alarm(action: 2, alarm: 1, memberID: $alarms['alarms'][0]['memberID']);           // مسح إنذار NOSPACE

// إعادة تنظيم (استعادة المساحة)
$etcd->maintenance()->defragment();

// تحقق تجزئة KV
$hash = $etcd->maintenance()->hash();

// الحصول على snapshot (بيانات ثنائية تُكتب في ملف)
$snapshot = $etcd->maintenance()->snapshot();
file_put_contents('/backup/etcd-snapshot.db', $snapshot);

// للقواعد الكبيرة اكتب إلى القرص بالتدفق: لا تقرأ قاعدة البيانات كاملة في الذاكرة
$bytes = $etcd->maintenance()->snapshotTo('/backup/etcd-snapshot.db');
// يكتب ملفًا مؤقتًا أولًا ولا يعيد التسمية إلا بعد اجتياز اختبار
// موجز sha256 في آخر 32 بايت، لذا لا تترك كتابة منقطعة ملفًا يشبه النسخة الاحتياطية؛ ويعيد عدد البايتات المكتوبة.
```

## أوضاع النقل

| الوضع | الحالة | التبعيات | حالة الاستخدام |
|------|------|------|---------|
| **HTTP** | متاح | ext-curl / stream / PSR-18 (أي واحد) | بلا اعتماد على أي امتداد، وجاهز فورًا |
| **gRPC** | RPC أحادية | ext-grpc + grpc/grpc + رسائل protobuf مُولَّدة | أداء عالٍ؛ البث وElection يحتاجان HTTP |
| **auto** | افتراضي | — | مطابق حاليًا لـ `http` (انظر أدناه) |

`auto` يكافئ `http`: فـgRPC حاليًا يغطي طلبات RPC الأحادية فقط — أما الاستدعاءات المتدفقة مثل watch / snapshot وElection فلا تزال بحاجة إلى HTTP، لذا فإن التبديل التلقائي سيسلب بصمت نصف الميزات ممّن ثبّتوا الامتداد. لا يُختار إلا بتمرير `'transport' => 'grpc'` صراحةً.

**الوضع الحالي لنقل gRPC (يرجى الانتباه):**
- **المُنفَّذ**: طلبات RPC الأحادية (`send()`) — فئات الرسائل مُولَّدة بـ`protoc` من `rpc.proto` في etcd v3.5، ويُبنى جسم الطلب كرسائل مُصنَّفة، وأسماء الحقول وأنواعها مضمونة من الـproto.
- **غير المُنفَّذ**: الاستدعاءات المتدفقة مثل watch وsnapshot، وكذلك `/v3/election/*` (وهو proto آخر، `v3electionpb`) — هذه المسارات **تُرفض بالاسم** مع بيان السبب، ولا تفشل بصمت.
- **بلا تحقق من الطرف إلى الطرف**: بيئة تطوير هذا المشروع لا تحتوي على `ext-grpc`، لذلك فإن فتح القناة وmetadata الاعتمادات و`_simpleRequest` والمُهَل وربط رموز الحالة كلها **مكتوبة يدويًا على غرار مخرجات grpc_php_plugin ولم تُجرَّب بأي استدعاء حقيقي**. توليد الرسائل وتجميع الطلبات لهما اختبارات، أما رحلة الشبكة فلا. إن أردت استخدام gRPC فتحقق بنفسك قبل الإنتاج.

### إعداد عميل PSR-18 HTTP يدويًا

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

## تكامل الأطر

### Laravel

يعمل بمجرد التثبيت. يكتشف `extra.laravel` في composer.json مزوّد الخدمة والواجهة (ServiceProvider و Facade) تلقائيًا.

```php
// عبر Facade
use Etcd;
Etcd::kv()->put('/foo', 'bar');
$val = Etcd::kv()->get('/foo');

// عبر حقن التبعيات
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

نشر ملف الإعداد:

```bash
php artisan vendor:publish --tag=etcd-config
# → config/etcd.php
```

إعداد `.env`:

```env
ETCD_ENDPOINTS=10.0.0.1:2379,10.0.0.2:2379
ETCD_USER=root
ETCD_PASSWORD=secret
```

### Hyperf

يعمل بمجرد التثبيت. يكتشف Hyperf الـ `ConfigProvider` تلقائيًا.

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

// أو عبر make مباشرة
$etcd = make(EtcdClient::class);
```

نشر الإعداد:

```bash
php bin/hyperf.php vendor:publish erikwang2013/etcd
# → config/autoload/etcd.php
```

### ThinkPHP

1. بعد التثبيت، سجّله في `app/service.php`:

```php
return [
    Erikwang2013\Etcd\Adapter\ThinkPHP\Service::class,
];
```

2. أنشئ ملف الإعداد `config/etcd.php`.

الاستخدام:

تم التحقق على ThinkPHP 8.1: ينتهي `php think service:discover` بنجاح، وتحل الحاوية `'etcd'` و`EtcdClient::class` إلى نفس نسخة العميل.

```php
// عبر Facade
use Erikwang2013\Etcd\Adapter\ThinkPHP\Facade;
Facade::kv()->put('/key', 'value');

// عبر الحاوية
app('etcd')->kv()->get('/key');
```

### Webman

يعمل بمجرد التثبيت، دون أي إعداد إضافي.

```php
use Erikwang2013\Etcd\EtcdClient;

$etcd = EtcdClient::instance();
$etcd->kv()->put('/key', 'value');
```

إذا احتجت إعدادًا مخصصًا، فحرّر `plugin/erikwang2013/etcd/config/etcd.php`.

### Yii2

يعمل فور التثبيت. سجّل المكوّن في إعدادات التطبيق: يربط `extra.bootstrap` الصنف `EtcdClient` بحاوية الحقن، فيحصل الحقن عبر المنشئ على النسخة نفسها التي يحتفظ بها المكوّن (إذا ثبّت بـ `--no-plugins` فأضف `Erikwang2013\Etcd\Adapter\Yii\Bootstrap::class` إلى مصفوفة `bootstrap`).

```php
// config/web.php
return [
    'components' => [
        'etcd' => [
            'class'   => Erikwang2013\Etcd\Adapter\Yii\Component::class,
            'options' => [                          // عند حذفه تُقرأ متغيرات البيئة ETCD_*
                'endpoints' => ['10.0.0.1:2379'],
                'timeout'   => 3.0,
            ],
        ],
    ],
];
```

```php
use Erikwang2013\Etcd\EtcdClient;

// عبر المكوّن
Yii::$app->etcd->kv()->put('/key', 'value');
$val = Yii::$app->etcd->kv()->get('/key');

// عبر حقن التبعية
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

يعمل فور التثبيت. يدمج yiisoft/config إعلان `config-plugin` الخاص بالحزمة في مجموعتَي `params` و`di`، فيصبح `EtcdClient` داخل الحاوية (يحتفظ yiisoft/di بالنسخ المشتركة فقط — فأي حقن يحصل على العميل نفسه).

```php
// config/common/params.php — إن حذفته تُستخدم قيم config/etcd.php الافتراضية (متغيرات ETCD_*);
// وإن كتبته فيُستبدل المفتاح بالكامل، فاذكر كل الحقول التي تحتاجها
return [
    'erikwang2013/etcd' => [
        'endpoints' => ['10.0.0.1:2379'],
        'timeout'   => 3.0,
    ],
];
```

```php
use Erikwang2013\Etcd\EtcdClient;

// أي action / service: يكفي الحقن من الحاوية
class MyService
{
    public function __construct(private EtcdClient $etcd) {}

    public function work(): void
    {
        $this->etcd->kv()->put('/key', 'value');
    }
}
```

## معالجة الاستثناءات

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
    // تعذّر الاتصال بعقدة etcd (عطل شبكي أو توقف الخدمة)
} catch (AuthException $e) {
    // فشل المصادقة (اسم مستخدم أو كلمة مرور خاطئة)
} catch (KeyNotFoundException $e) {
    // المفتاح غير موجود عند getOrFail()
} catch (EtcdException $e) {
    // أخطاء أخرى من خادم etcd
}
```

## بنية المشروع

```
erikwang2013/etcd/
├── composer.json                    # تعريف الحزمة: تحميل تلقائي PSR-4 + اكتشاف تلقائي لـ Laravel / Hyperf / Yii2 / Yii3
├── phpunit.xml.dist                 # إعداد PHPUnit (مجموعة unit)
├── protos/                          # proto المصدر من etcd v3.5 + سكربت التوليد + المخرجات المُولَّدة (لـgRPC)
├── .github/workflows/ci.yml         # بوابة قبل الدمج: مصفوفة unit / حدّ الصياغة / التكامل / توثيق i18n
├── config/etcd.php                  # الإعداد الافتراضي، يُنشر لكل إطار (يقرأ متغيرات ETCD_*)
├── .github/workflows/release.yml    # وسم ونشر تلقائي عند الدفع إلى main
├── scripts/i18n/                    #   أدوات التوثيق: الكتالوجات، بناء المخططات، فحص الترجمات
├── docs/                            # التوثيق والمخططات
│   ├── design-cn.md                 #   مستند التصميم
│   ├── i18n/                        #   ملفات README والمخططات المترجمة لـ 13 لغة
│   ├── pet.svg                      #   حيوان المشروع Etchy
│   ├── architecture.svg             #   مخطط التصميم المعماري
│   ├── features.svg                 #   مخطط تصميم الوظائف
│   └── lifecycle.svg                #   مخطط دورة الحياة
├── src/
│   ├── EtcdClient.php               # الواجهة العليا + الكائن المفرد: وصولات الأنظمة الفرعية الثمانية
│   ├── Mascot.php                   # نقطة الوصول إلى حيوان المشروع Etchy (svg / dataUri / path)
│   ├── Install.php                  # خطّاف إضافة Webman (WEBMAN_PLUGIN)
│   ├── Transport/                   # طبقة النقل
│   │   ├── TransportInterface.php   #   تجريد النقل: send / sendRaw / watch
│   │   ├── TransportSelector.php    #   اختيار تلقائي لـ auto / http / grpc
│   │   ├── HttpTransport.php        #   نقل HTTP JSON (كامل وجاهز)
│   │   ├── GrpcTransport.php        #   نقل gRPC (طلبات أحادية؛ البث يُرفض مع بيان السبب)
│   │   └── GrpcStub.php             #   صنف فرعي لـGrpc\BaseStub (ملف مستقل، لا يُحمَّل عند غياب الامتداد)
│   ├── Kv/KvClient.php              # قراءة/كتابة KV / فحص بالبادئة / معاملات / ضغط
│   ├── Watch/WatchClient.php        # مراقبة تغييرات Watch + استئناف بعد الانقطاع
│   ├── Lease/LeaseClient.php        # عقد Lease عبر grant / keepAlive / revoke
│   ├── Auth/                        # مصادقة وتخويل Auth
│   │   ├── AuthClient.php           #   مفتاح المصادقة وحالتها
│   │   ├── UserClient.php           #   CRUD للمستخدمين + ربط الأدوار
│   │   └── RoleClient.php           #   CRUD للأدوار + الصلاحيات
│   ├── Cluster/ClusterClient.php    # إدارة أعضاء العنقود Cluster
│   ├── Election/                    # Election — الانتخاب (campaign / leader / observe / resign)
│   ├── Lock/LockClient.php          # Lock — قفل موزّع (فوق Election؛ لا وجود لـ/v3/lock/* في البوابة)
│   ├── Maintenance/                 # صيانة Maintenance: status / alarm / defrag / snapshot
│   ├── Exception/                   # تدرّج الاستثناءات
│   ├── Support/                     # فك ترميز مشترك: KeyValue / Int64، ومقبض إلغاء WatchHandle
│   └── Adapter/                     # محوّلات الأطر
│       ├── Laravel/                 #   ServiceProvider + Facade
│       ├── Hyperf/                  #   ConfigProvider
│       ├── ThinkPHP/                #   Service + Facade
│       ├── Yii/                     #   Component + Bootstrap
│       └── Yii3/                    #   config-plugin (params + di)
└── tests/
    ├── Unit/                        # اختبارات وحدة (لكل عميل / نقل / محوّل / صنف رسالة)
    ├── transport_test.php           # اختبارات تكامل (مع etcd حقيقي)
    └── Support/                     # FakeTransport وبدائل PSR HTTP
```

## الاختبارات

```bash
composer install
vendor/bin/phpunit --no-coverage tests/Unit     # اختبارات وحدة (بدائل في الذاكرة، 277 اختبارًا / 1141 تأكيدًا)

# التكامل: تُحضر المجموعة بوابتها الوهمية التي تحاكي الحقيقية (تأطير chunked + غلاف {"result":…} + int64 كسلاسل)
php -d zend.assertions=1 -d assert.exception=1 tests/transport_test.php
```

تضم المجموعة حاليًا 277 اختبار وحدة / 1141 تأكيدًا و41 حالة تكامل؛ وتمر جميعها على PHP 8.5.6 و8.6.1 (على 8.6 يظهر تحذير إهمال واحد فقط من `google/protobuf` نفسه).

**التحقق على عنقود حقيقي (مستحسن):** أعطِ المجموعة نفسها عنوان etcd حقيقي — ستُشغّل الحالات ذاتها وتتحقق من تطابق البوابة الوهمية والحقيقية (التأطير، الغلاف، ترميز int64):

```bash
docker run -d --name etcd -p 2379:2379 quay.io/coreos/etcd:v3.5.17 \
  /usr/local/bin/etcd --name n1 --data-dir /d \
  --listen-client-urls http://0.0.0.0:2379 --advertise-client-urls http://127.0.0.1:2379 \
  --listen-peer-urls http://0.0.0.0:2380 --initial-advertise-peer-urls http://127.0.0.1:2380 \
  --initial-cluster n1=http://127.0.0.1:2380

ETCD_REAL=127.0.0.1:2379 php -d zend.assertions=1 -d assert.exception=1 tests/transport_test.php
```

> لماذا يستحق ذلك: حمل هذا المشروع سابقًا مجموعة عيوب (watch معطّل تمامًا، تسع دوال بلا وسائط تُعيد 400،
> keepAlive يرفع دائمًا) بينما 40+ اختبارًا ناجح — كان البديل والبوابة الحقيقية يختلفان **في التأطير والغلاف معًا**.
> وقد أُصلحت، وهذا الوضع التفاضلي هو ما يمنع تكرار الصنف نفسه.

تُحفظ أيضًا اتساق التوثيق والمخططات عبر سكربتات:

```bash
python3 scripts/i18n/check_translations.py      # 13 ترجمة: المبدّل، الروابط، الكتالوج، بنية الكتل
python3 scripts/i18n/build_diagrams.py --check --all   # مخططات بـ 13 لغة: كل نص مقيس
python3 scripts/i18n/sync_zh_readme.py --check  # نسخة zh متزامنة مع README الجذر
```

تُشغّل CI (`.github/workflows/ci.yml`) كل ما سبق: اختبارات وحدة على PHP 8.2–8.6، وحد أدنى نحوي على PHP 8.0/8.1، ومجموعة التكامل (مع تمرير تفاضلي مقابل etcd حقيقي في حاوية خدمة)، وتلك الفحوص الثلاثة للتوثيق.

## المعمارية والمخططات

المخططات الثلاثة مرتّبة وفق «البنية ← القدرات ← التتابع الزمني»، ويمكن فتح كل منها على حدة:

| المخطط | السؤال الذي يجيب عنه | الملف |
|----|-----------|------|
| التصميم المعماري | إلى أي طبقات ينقسم، وإلى أين تتجه التبعيات، وكيف تتفرع الأخطاء | [`docs/architecture.svg`](diagrams/ar/architecture.svg) |
| تصميم الوظائف | ما الطرق التي يوفرها كل نظام فرعي، وما التزاماتها السلوكية | [`docs/features.svg`](diagrams/ar/features.svg) |
| دورة الحياة | كيف تكتمل دورة الطلب / المراقبة / الإيجار كلٌّ على حدة | [`docs/lifecycle.svg`](diagrams/ar/lifecycle.svg) |

### التصميم المعماري

![مخطط التصميم المعماري](diagrams/ar/architecture.svg)

### تصميم الوظائف

![مخطط تصميم الوظائف](diagrams/ar/features.svg)

### دورة الحياة

![مخطط دورة الحياة](diagrams/ar/lifecycle.svg)

### استخدام Etchy في الكود

تُنشر الرسوم مع الحزمة، و`Mascot` هو نقطة الوصول الوحيدة إليها، فلا حاجة إلى نسخ نسخة أخرى عند بناء لوحة إدارة أو صفحة حالة:

```php
use Erikwang2013\Etcd\Mascot;

echo Mascot::svg();                                          // كود SVG، يُضمَّن مباشرة
echo '<img src="' . Mascot::dataUri() . '" alt="Etchy">';    // data URI، دون الحاجة إلى مجلد web
copy(Mascot::path(), __DIR__ . '/public/etcd.svg');          // أو انسخه بنفسك إلى مجلد ثابت
```

في Laravel يمكن النشر مباشرة إلى `public/`:

```bash
php artisan vendor:publish --tag=etcd-assets
# → public/vendor/etcd/pet.svg
```

## مفتوح المصدر ليس سهلًا، ودعمكم مرحّب به / Support This Project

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
