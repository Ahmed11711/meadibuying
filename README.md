# داشبورد إعلانات Meta والمبيعات

Laravel 13 + Inertia 3 + Vue 3 + Tailwind 4 + MySQL 8. الواجهة عربي RTL.

المراحل: **1. الإعدادات ومزامنة Meta (دي)**، 2. الشيت والمطابقة، 3. المؤشرات والقرارات، 4. إدارة الإعلانات ومتابعة واتساب.

## التشغيل على جهازك

محتاج PHP 8.3+ (مع `pdo_mysql` و`intl` و`openssl`)، وComposer 2، وNode 22+، وMySQL 8.

```sql
CREATE DATABASE ads_dashboard CHARACTER SET utf8mb4;
CREATE USER 'ads'@'localhost' IDENTIFIED BY 'كلمة-سر-قوية';
GRANT ALL ON ads_dashboard.* TO 'ads'@'localhost';
```

```bash
composer install
cp .env.example .env            # وحط DB_PASSWORD
php artisan key:generate
php artisan migrate
npm ci --ignore-scripts && npm run build
php artisan app:user you@example.com   # مفيش تسجيل عام، المستخدمين من هنا بس
```

وبعدين شغّل التلاتة، كل واحد في نافذة:

```bash
php artisan serve            # http://localhost:8000
php artisan queue:work       # بينفذ المزامنة
php artisan schedule:work    # بيبدأها كل ساعة
```

لتجربة الواجهة ببيانات وهمية قبل الربط: `php artisan demo:seed`، وللمسح `php artisan demo:seed --clear`.

## على السيرفر

- في `.env`: `APP_ENV=production`، `APP_DEBUG=false`، `APP_URL=https://...`، `SESSION_SECURE_COOKIE=true`. لازم HTTPS.
- Document root هو مجلد `public`.
- Cron: `* * * * * cd /path && php artisan schedule:run >> /dev/null 2>&1`
- Supervisor: `php artisan queue:work --tries=2 --timeout=900 --max-time=3600` بعامل واحد (`numprocs=1`) و`stopwaitsecs=910`.
- بعد كل تحديث: `composer install --no-dev -o && npm ci --ignore-scripts && npm run build && php artisan migrate --force && php artisan optimize && php artisan queue:restart`
- **خد نسخة من `APP_KEY`.** التوكن ومفتاح جوجل متشفرين بيه، ولو ضاع هتدخلهم تاني.

## ربط Meta

1. Business Settings ← System Users ← اعمل مستخدم وضيفه على الحساب الإعلاني بصلاحية عرض الأداء.
2. Generate Token بصلاحية `ads_read` بس.
3. في صفحة الإعدادات حط التوكن ورقم الحساب واضغط "احفظ واختبر". الاختبار بيجرب نفس طلبات المزامنة.
4. اضغط "حدّث الآن". أول مرة بتجيب آخر 90 يوم (`META_BACKFILL_DAYS`).

`v25.0` متوقع يتوقف في Marketing API يوم 23 فبراير 2027. غيّر الإصدار من الإعدادات قبلها.

## المزامنة بتشتغل إزاي

| النوع | إمتى | بتجيب إيه |
|---|---|---|
| hourly / manual | كل ساعة، أو "حدّث الآن" | العناصر الحالية + آخر 3 أيام |
| nightly | 4 الفجر بتوقيت القاهرة | المؤرشف والمحذوف + آخر 28 يوم |
| backfill | أول مزامنة ناجحة | آخر 90 يوم |

- كل مزامنة متقسمة خطوات. لو Meta قالت "هدّي"، بتستنى المدة المطلوبة وتكمل من نفس الخطوة.
- **الوصول والتكرار ومتوسط المشاهدة** بيتطلبوا من Meta للفترة كلها، لأن جمع الأيام بيعد نفس الشخص أكتر من مرة. ممكن ياخدوا ثواني في أول فتحة للفترة.
- الأيام بتوقيت الحساب الإعلاني. لو مش `Africa/Cairo` هيظهر تنبيه.
- المشتريات: أول قيمة موجودة من `omni_purchase` ثم `purchase` ثم `onsite_conversion.purchase`.
- تقسيمات الحملة والمجموعة هي مجموع إعلاناتها.

## الأمان

- الأسرار متشفرة في الداتابيز، ومش بترجع للمتصفح غير آخر 4 حروف. إيميل الـ Service Account بيظهر كامل لأنك محتاجه لمشاركة الشيت.
- توكن Meta بيتبعت في الهيدر مش في الرابط، وفيه فلتر على كل الـ logs بيمسح أي توكن (`app/Support/SecretScrubber.php`).
- Google بصلاحية `spreadsheets.readonly`.

## الاختبارات

```bash
php artisan test
```

الاختبارات مش بتكلم Meta أو Google الحقيقيين. ردود الـ API فيها مكتوبة حسب الوثائق.

## المراجع الرسمية

[Insights](https://developers.facebook.com/docs/marketing-api/insights/) · [Breakdowns](https://developers.facebook.com/docs/marketing-api/insights/breakdowns/) · [AdsActionStats](https://developers.facebook.com/docs/marketing-api/reference/ads-action-stats/) · [Rate Limits](https://developers.facebook.com/docs/marketing-api/overview/rate-limiting) · [Best Practices](https://developers.facebook.com/docs/marketing-api/insights/best-practices/) · [Business SDK](https://github.com/facebook/facebook-python-business-sdk) · [Sheets API](https://developers.google.com/workspace/sheets/api/reference/rest/v4/spreadsheets.values/get)
