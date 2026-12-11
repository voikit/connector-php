<div dir="rtl">

# voikit/connector (PHP)

هر فروشگاه، CMS، CRM یا نرم‌افزار اختصاصی را به [ویکیت](https://voikit.com) وصل کنید: محصولات، پرسش‌های متداول و صفحه‌ها در دانش دستیار هوشمند به‌روز می‌مانند، رویدادهای فروشگاه به CRM حساب می‌رسد، دستیار وضعیت سفارش و موجودی را زنده و امن از سیستم شما می‌پرسد و وب‌هوک‌های ویکیت را بررسی می‌کنید.

‏PHP 7.2 به بالا با ext-curl و ext-json. یک worker همگام‌سازی (صف، ادامه از جای قطع‌شده) و پل Laravel هم همراهش است. برای وردپرس افزونهٔ **Voikit Connect** را نصب کنید.

</div>

```bash
composer require voikit/connector
```

<div dir="rtl">

## ۱. اتصال (فقط یک بار)

در پنل: **کسب‌وکار من ← بانک اطلاعات ← افزودن دانش ← سیستم خودم** و کد اتصال بسازید (۸ رقم، ۱۰ دقیقه، یک‌بارمصرف).

</div>

```php
use Voikit\Connector;

$creds = Connector::pair('https://voikit.com', '1234-5678', 'https://shop.example.com', array(
    'endpoint' => 'https://shop.example.com/voikit',
    'streams' => array('products', 'faq'),
    'events' => array('order.paid', 'cart.abandoned'),
    'operations' => array(array(
        'key' => 'order_status', 'title' => 'وضعیت سفارش', 'path' => '/ops/order_status',
        'params' => array(array('name' => 'order_id', 'label' => 'شمارهٔ سفارش'), array('name' => 'phone', 'from' => 'context:phone')),
    )),
));
// host، connectorId، apiKey و signingSecret را رمزگذاری‌شده نگه دارید؛ دوباره نشان داده نمی‌شود.
```

<div dir="rtl">

## ۲. همگام‌سازی و رویدادها

</div>

```php
$voikit = new Connector($creds);
$voikit->fullSync('products', productsGenerator());   // همه؛ هر چه نفرستید از دانش برداشته می‌شود
$voikit->upsert('products', array(array('id' => '11', 'name' => 'کفش دویدن', 'price' => 1200000, 'inStock' => true)));
$voikit->remove('products', array('12'));
$hb = $voikit->heartbeat(array('stats' => array('products' => 420)));   // هر چند دقیقه

$voikit->events(array(array(
    'id' => 'order-1042-paid', 'type' => 'order.paid',
    'customer' => array('phone' => '09121234567', 'name' => 'سارا'),
    'data' => array('orderCode' => 'DLC-1042', 'total' => 1850000, 'currency' => 'IRT'),
)));
```

<div dir="rtl">

## ۳. پاسخ به استعلام زنده

</div>

```php
// public/voikit/index.php
Connector::respond(Connector::handleOperation($creds['signingSecret'], $creds['connectorId'], array(
    'order_status' => function ($params, $context) {
        $order = findOrder($params['order_id']);
        if (!$order || !Connector::samePhone($order->phone, $context['phone'])) {
            return array('ok' => false, 'message' => 'سفارشی با این شماره و موبایل پیدا نشد.');
        }
        return array('ok' => true, 'data' => array('status' => $order->status), 'text' => "سفارش {$order->id}: {$order->statusLabel}");
    },
), function ($nonce) { return !apcu_add('voikit_n_' . $nonce, 1, 600); }));
```

<div dir="rtl">

شناسهٔ اتصال، امضا و پنجرهٔ ۳۰۰ ثانیه بررسی می‌شود؛ تابع nonce جلوی ارسال دوبارهٔ یک درخواست شنودشده را می‌گیرد. «پیدا نشد» و «مال شما نیست» باید یک جواب داشته باشند.

## ۴. بررسی وب‌هوک‌های ویکیت

</div>

```php
$hook = Connector::verifyWebhook(getenv('VOIKIT_WEBHOOK_SECRET'), file_get_contents('php://input'), getallheaders());
if (!$hook['ok']) { http_response_code(401); exit; }
// $hook['event']، $hook['id'] (در هر تلاش دوباره همان است)، $hook['attempt']، $hook['test']
```

<div dir="rtl">

## فروشگاهی که خودش همگام می‌ماند: worker

`Voikit\Sync\Worker` همان چیزی است که یک فروشگاه واقعی لازم دارد: صف در پایگاه‌دادهٔ فروشگاه، همگام‌سازی کاملی که از جای قطع‌شده ادامه می‌دهد، heartbeat، تنظیمات مالک، رویدادهای CRM و نشانی استعلام زنده. شما فقط یک adapter ‏(`Voikit\Contracts\ShopAdapter`) می‌نویسید. جزئیات و نمونه در [README.md](./README.md).

**Laravel:** ‏`VoikitServiceProvider` خودکار شناسایی می‌شود؛ `VOIKIT_ADAPTER` را تنظیم کنید، migration را اجرا کنید و `php artisan voikit:work` را هر دقیقه زمان‌بندی کنید. فرمان‌ها: `voikit:pair`، `voikit:work`، `voikit:sync`، `voikit:status`، `voikit:disconnect`.

## خطاها

`Voikit\VoikitException` با `status`، `errorCode`، `retryAfter` و `requestId`. خطای شبکه، timeout، ‏429 و ‏5xx خودکار دوباره تلاش می‌شوند.

مرجع کامل: `https://voikit.com/api/docs?lang=fa` (بخش «اتصال سایت و فروشگاه»).

</div>
