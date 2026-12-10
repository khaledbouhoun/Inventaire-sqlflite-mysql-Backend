<div dir="rtl">

# إضافة عميل جديد إلى Inventaire

كل عميل له **سيرفر (أو حساب cPanel) خاص، وقاعدة بيانات خاصة، ومفاتيح خاصة**، لكن **نفس الكود**. كل `push` على `main` يُختبر مرة واحدة ثم يُنشر على كل العملاء تلقائياً.

في الأمثلة: اسم العميل `client3` والدومين `client3.example.dz`. استبدلهما في كل مكان.

**قاعدة الاسم:** اسم قصير بحروف إنجليزية صغيرة (مثل `wiffak`)، ونفس الاسم يُستعمل في الأماكن الثلاثة: مجلد السيرفر `client3_inventaire_backend`، وبيئة GitHub `client3`، وقائمة `DEPLOY_TARGETS`.

---

## الجزء 1: cPanel (من المتصفح، حوالي 5 دقائق)

1. **الدومين:** Domains ← Create A New Domain
   - Domain: `client3.example.dz`
   - Document Root: `client3_inventaire_backend/public` (خارج `public_html`)
2. **PHP:** MultiPHP Manager (أو Select PHP Version) ← اختر **PHP 8.3** أو أحدث لهذا الدومين. الإضافات المطلوبة: `pdo_mysql`، `mbstring`، `gd`، `zip`.
3. **SSL:** SSL/TLS Status ← Run AutoSSL. انتظر حتى يصبح الدومين أخضر.
4. **قاعدة البيانات:** MySQL® Databases
   - Create New Database: `client3` (يصبح `<مستخدم cPanel>_client3`)
   - Add New User: نفس الاسم، وكلمة مرور قوية (احفظها)
   - Add User To Database ← **ALL PRIVILEGES**
5. **SSH:** تأكد أن الدخول بـ SSH مفعّل لهذا الحساب (Security ← SSH Access). إذا لم يكن مفعّلاً، اطلبه من الاستضافة.

> إذا كان cPanel قد أنشأ المجلد `client3_inventaire_backend` (فيه `public` فارغ)، احذفه أو غيّر اسمه قبل الخطوة التالية، لأن `git clone` يحتاج مجلداً غير موجود.

## الجزء 2: السيرفر (بأمر واحد)

ادخل بـ SSH ثم:

```bash
cd ~
git clone https://github.com/khaledbouhoun/inventaire-backend.git client3_inventaire_backend
cd client3_inventaire_backend
bash scripts/deploy/setup-client.sh client3 client3.example.dz
```

السكربت يسألك عن: اسم القاعدة، ومستخدمها، وكلمة مرورها (من الجزء 1)، ثم اسم أول مدير وكلمة مروره (8 أحرف على الأقل). كلمات المرور لا تظهر على الشاشة. ويقوم وحده بما يلي:

- يجد PHP ≥ 8.3 و composer (ويثبّته إذا لم يكن موجوداً).
- `composer install --no-dev`.
- ينشئ `.env` كاملاً: `APP_ENV=production`، `APP_DEBUG=false`، `APP_KEY` جديد، **`APP_API_KEY` جديد** خاص بهذا العميل.
- ينشئ الجداول (`migrate`) وأول مدير.
- يجهّز git لملفات cPanel (`.htaccess` و `.user.ini`).
- ينشئ **مفتاح SSH خاصاً بـ GitHub Actions** ويفعّله على الحساب.
- يطبع في النهاية **كل القيم** التي ستحتاجها في الجزء 3 والجزء 4.

يجب أن يظهر في النهاية `HTTP 401`، أي أن الموقع يعمل ويطلب المفتاح. السكربت آمن إذا أعدت تشغيله: لا يكتب فوق `.env` موجود، ولا ينشئ مديراً ثانياً.

إذا كان العميل سينقل بيانات قديمة، استوردها الآن عبر phpMyAdmin (قبل أن يبدأ العمل عليه).

## الجزء 3: GitHub (من المتصفح)

**أ. البصمة:** على جهازك في PowerShell:
```
ssh-keyscan -p <port> <host>
```

**ب. البيئة:** inventaire-backend ← Settings ← Environments ← New environment ← الاسم `client3`

| Environment secrets | القيمة |
|---|---|
| `SSH_PRIVATE_KEY` | ناتج `cat ~/.ssh/gha_client3` على السيرفر (كل الأسطر من BEGIN إلى END) |
| `SSH_HOST` | عنوان السيرفر |
| `SSH_PORT` | منفذ SSH |
| `SSH_USER` | مستخدم cPanel (يطبعه السكربت) |
| `SSH_KNOWN_HOSTS` | ناتج `ssh-keyscan` من (أ) |

| Environment variables | القيمة |
|---|---|
| `DEPLOY_TARGET` | `client3` (نفس اسم البيئة، إلزامي) |
| `DEPLOY_PATH` | `client3_inventaire_backend` |
| `SERVER_PHP_BIN` | فقط إذا طبعه السكربت |
| `HEALTHCHECK_URL` | `https://client3.example.dz/api/test` |

بعد النسخ احذف المفتاح الخاص من السيرفر: `rm ~/.ssh/gha_client3`

**ج. القائمة:** Settings ← Secrets and variables ← Actions ← تبويب **Variables** ← `DEPLOY_TARGETS` ← Edit، وأضف الاسم:
```
["zakawatt","wiffak","client3"]
```
(إذا لم يكن المتغير موجوداً، أنشئه بهذه القيمة. علامات `"` والأقواس `[ ]` ضرورية.)

**د. التجربة:** Actions ← `ci-cd` ← Run workflow ← Branch `main`، و`target` = `client3`. يجب أن تنجح مهمة `Deploy to client3`. من الآن، كل `push` على `main` يصل إلى هذا العميل أيضاً.

## الجزء 4: التطبيقات للعميل

في `env.json` لتطبيق Android وتطبيق Windows، ضع قيم هذا العميل (يطبعها السكربت):
- رابط الـ API: `https://client3.example.dz/api`
- `APP_API_KEY` الخاص بالعميل

ثم ابنِ نسخة لكل عميل (`flutter build apk --debug` لـ Android، و build Windows) وسلّمها له. لا تعطِ عميلاً نسخة فيها مفتاح عميل آخر.

بعد أول دخول بحساب المدير من تطبيق Windows:
- أنشئ المستخدمين والمواقع (lemplacements).
- اختر **Paramètres ← Type de client** (QR أو Code-barres) إذا كانت هذه الميزة موجودة في نسختك.

---

## ملخص سريع (Checklist)

- [ ] cPanel: دومين ← `client3_inventaire_backend/public`، PHP 8.3، SSL، قاعدة + مستخدم
- [ ] SSH: `git clone` ثم `bash scripts/deploy/setup-client.sh client3 <domain>` ← `401`
- [ ] GitHub: بيئة `client3` (5 secrets + `DEPLOY_TARGET` + `DEPLOY_PATH` + `HEALTHCHECK_URL`)
- [ ] GitHub: أضف `client3` إلى `DEPLOY_TARGETS`
- [ ] `rm ~/.ssh/gha_client3` على السيرفر
- [ ] Actions ← Run workflow ← `client3` ← أخضر
- [ ] التطبيقات: `env.json` بالرابط والمفتاح، build، تسليم

## إيقاف عميل

احذف اسمه من `DEPLOY_TARGETS`. لن يُنشر عليه شيء بعد ذلك، ويبقى موقعه يعمل بآخر نسخة.

## أخطاء شائعة

| الخطأ في Actions | السبب |
|---|---|
| `must define the variable DEPLOY_TARGET` | البيئة غير موجودة، أو اسمها مختلف، أو ينقصها `DEPLOY_TARGET` |
| `secret for KEY is missing` | سر ناقص في البيئة |
| `Host key verification failed` | `SSH_KNOWN_HOSTS` خاطئ أو ناقص |
| `Permission denied (publickey)` | المفتاح غير مفعّل على السيرفر، أو نُسخ ناقصاً |
| `tracked files were edited on the server` | ملف عُدّل يدوياً على السيرفر: `git status` ثم `git diff > ~/edits.patch` و `git checkout -- .` |
| `DEPLOY_TARGETS must be a JSON list` | كتابة القائمة خاطئة؛ يجب أن تكون مثل `["a","b"]` |

</div>
