# داشبورد إعلانات Meta والمبيعات

Laravel 13 + Inertia 3 + Vue 3 + Tailwind 4 + MySQL 8. الواجهة عربي RTL.

المراحل: 1. الإعدادات ومزامنة Meta (خلصت)، **2. الشيت والمطابقة (دي)**، 3. المؤشرات والقرارات، 4. إدارة الإعلانات ومتابعة واتساب.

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
php artisan schedule:work    # بيبدأها كل ساعة، وبيقرا الشيت كل 10 دقايق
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

## ربط شيت المبيعات

1. في [Google Cloud Console](https://console.cloud.google.com/) اعمل مشروع وفعّل **Google Sheets API**.
2. IAM & Admin ← Service Accounts ← Create. مش محتاج أي Role.
3. افتح الحساب ← Keys ← Add key ← JSON. هينزل ملف، ما تبعتهوش لحد.
4. في الشيت: Share ← حط إيميل الـ Service Account كـ **Viewer**.
5. من الإعدادات ارفع الملف وحط الرابط واضغط "احفظ واختبر"، وبعدها اختار التابات والأعمدة واحفظ.
6. من صفحة "المبيعات" اضغط "حدّث".

لازم يكون Google Sheet، مش ملف Excel مرفوع على Drive.

### قواعد الحساب

- الأكواد بتتوحد: `15M = M15`، `1ST = ST1`، `03TA = TA03`. `TA3` و`TA03` مش بيتربطوا تلقائياً، بس بيظهروا كاقتراح.
- لو أكتر من إعلان بنفس الكود، بنستخدم الحملة والمجموعة من تاب الأكواد. لو لسه مش واضح، بتربطه يدوي.
- أوردر = بيع كامل أو تقسيط جديد. "تكملة قسط" بتتجمع في المحصل بس. "طيسقت" = "تقسيط". أي حالة تانية مكتوبة بتتحسب بيع كامل، وكلها ظاهرة في تاب "حالات الدفع".
- التاريخ المكتوب كنص بيتقري يوم/شهر/سنة.
- مكرر = نفس الرقم اشترى نفس الكورس مرتين. بيظهر كتنبيه ولسه محسوب.
- كل قراءة بتبدل النسخة المحلية كلها، فأي تعديل أو حذف في الشيت بيظهر. لو القراءة فشلت، القديم بيفضل.

## القرارات والتحليل

- **القرار المقترح** بيظهر بعد ما تحدد "تكلفة البيع المستهدفة" من الإعدادات. القواعد كلها بتتعدل من نفس المكان، وكل قرار جنبه سببه. القرار اقتراح بس، والداشبورد مش بيغير أي حاجة على Meta.
- **"ليه نجح أو فشل؟"** تحت كل إعلان: بيقارن أرقامه بإعلانات من نفس النوع (فيديو أو صورة) في نفس الفترة، أو بالإعلانات اللي اخترتها في صفحة المقارنة. سبب محتمل من الأرقام والـ Tags، مش من محتوى الفيديو، وبيتجاهل الفروق اللي ممكن تكون صدفة. مش محتاج أي اشتراك.
- **الفيديوهات** (`/videos`): كل فيديو وتحته أرقامه ونتيجته، مع ترتيب وفلتر بأي مؤشر من Meta، وبالحملة والهدف والمكان والسن والنوع والمحافظة.
  - باقي مؤشرات Meta بتتخزن في `ad_extras_daily`، وأول تحديث بعد الإضافة بيجيبها لآخر 90 يوم. لو Meta رفضت حقل فيها، المزامنة الأساسية بتكمل.
  - الربح = المحصل في الشيت − الصرف، من غير أي مصاريف تانية.
  - "15 ثانية" هي ThruPlay من Meta: اتفرج 15 ثانية أو كمّل الفيديو لو أقصر.
  - الفيديو المستخدم في كذا إعلان بيتجمع بـ `video_id`. لو اترفع كذا مرة، كل نسخة بتظهر لوحدها.
  - "عالي" = متوسط فيديوهات الفترة أو أعلى.
  - لو عمر ما فيه أوردر اتربط بالفيديو، وفي الفترة أوردرات من غير كود أو كودها مش مربوط، بيظهر "مبيعاته مش معروفة" بدل "خسران".
- **الـ Tags** (نوع البداية، العرض، الشكل) بتتكتب من صفحة الإعلان أو المقارنة، ومحتاجة إعلانين على الأقل من كل نوع عشان النمط يظهر.
- **التقارير**: الأسبوع (من السبت)، الشهر، أو أي فترة، مع المقارنة بالفترة اللي قبلها، وتصدير CSV وطباعة أو PDF.
- **الأقساط المتبقية** = سعر الكورس − كل اللي العميل دفعه فيه. السعر بيتكتب من صفحة "الأداء والأقساط".

## الأمان

- أسماء العملاء وأرقامهم متشفرة في الداتابيز بـ `APP_KEY`.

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
