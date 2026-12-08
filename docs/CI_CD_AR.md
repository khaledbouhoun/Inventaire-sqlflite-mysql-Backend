<div dir="rtl">

# النشر التلقائي (CI/CD) للـ Backend على سيرفرات cPanel

نفس الكود يُنشر على كل سيرفرات العملاء. حالياً:

| العميل (Environment) | السيرفر | المجلد | الدومين |
|---|---|---|---|
| `zakawatt` | `solaris.octenium.net` منفذ 5804، مستخدم `fkserart` | `~/inventaire_backend` | `inventaire.zakawatt.com` |
| `wiffak` | `141.95.169.63` منفذ 5804، مستخدم `softel` | `~/wiffak_inventaire_backend` | `wiffak.softel.dz` |

لكل عميل `.env` خاص به (قاعدة بيانات، `APP_KEY`، `APP_API_KEY`) ونسخه الاحتياطية على سيرفره.

## كيف يعمل

1. عند كل `push` أو Pull Request على أي فرع، يشغّل GitHub Actions الاختبارات مرتين: مرة على SQLite ومرة على MySQL 8 (مثل السيرفر).
2. عند `push` على الفرع **`main`** ونجاح كل الاختبارات، يتصل GitHub **بكل سيرفر** عبر SSH (كل سيرفر في مهمة مستقلة؛ فشل سيرفر لا يوقف الآخر) ويشغّل `scripts/deploy/deploy.sh` الذي يقوم بما يلي:
   - يتحقق: وجود `.env`، عدم وجود تعديلات يدوية على ملفات المشروع في السيرفر، PHP ≥ 8.3، وجود composer و mysqldump.
   - `php artisan down` (وضع الصيانة؛ الهواتف تحتفظ ببياناتها وتعيد المحاولة لاحقاً).
   - **نسخة احتياطية** من قاعدة البيانات بـ `mysqldump` في `~/backups/<اسم مجلد المشروع>/` (يحتفظ بآخر 15 نسخة) ويتحقق أنها كاملة.
   - ينقل الكود إلى الـ commit المختبَر، ثم `composer install --no-dev`.
   - `php artisan migrate --force`
   - `config:cache` و `route:cache` و `view:cache` ثم `php artisan up`.
3. يفحص GitHub بعد ذلك الرابط `https://inventaire.zakawatt.com/api/test` (اختياري).

**الأمان عند الفشل:**
- إذا فشل شيء **قبل** الـ migration: يرجع الكود القديم ويعود الموقع للعمل، ولا يتغير شيء في قاعدة البيانات.
- إذا فشلت الـ migration أو ما بعدها: يبقى الموقع **في وضع الصيانة عمداً**، ويطبع مسار النسخة الاحتياطية. اقرأ `storage/logs/laravel.log` وأصلح ثم انشر من جديد.
- السكربت **لا يكتب أبداً** في ملف `.env`، يقرأ منه إعدادات قاعدة البيانات فقط.

---

## الإعداد (مرة واحدة)

### 1. على السيرفر: PHP و composer

الأمر `php` العادي في السيرفر هو 8.1، والمشروع يحتاج 8.3 أو أكثر (بسبب composer.lock). استعمل PHP 8.3:

```bash
/opt/alt/php83/usr/bin/php -v          # يجب أن يظهر 8.3
cd ~ && curl -sS https://getcomposer.org/installer | /opt/alt/php83/usr/bin/php   # ينشئ ~/composer.phar
which mysqldump git                     # يجب أن يظهر المساران
```

إذا لم يوجد المسار `/opt/alt/php83/usr/bin/php` جرّب: `ls /opt/alt/php8*/usr/bin/php /opt/cpanel/ea-php8*/root/usr/bin/php`

### 2. على السيرفر: أول تثبيت يدوي

المشروع في `~/inventaire_backend` و Document Root للدومين هو `inventaire_backend/public`. يجب أن يكون هذا قد تم مرة واحدة يدوياً:

```bash
cd ~/inventaire_backend
/opt/alt/php83/usr/bin/php ~/composer.phar install --no-dev --optimize-autoloader
# أنشئ .env يدوياً (APP_KEY، DB_*، APP_API_KEY ...) ثم:
/opt/alt/php83/usr/bin/php artisan key:generate   # فقط إذا كان APP_KEY فارغاً
git status          # يجب ألا يظهر أي ملف معدّل (M)
```

### 3. إنشاء مفتاح SSH خاص بـ GitHub Actions

على جهازك (Windows PowerShell أو Git Bash)، **بدون كلمة مرور** (اضغط Enter عند السؤال):

```bash
ssh-keygen -t ed25519 -C "github-actions-deploy" -f github_deploy_key
```

ينتج ملفان:
- `github_deploy_key` ← **المفتاح الخاص** (سري، يوضع فقط في GitHub Secrets).
- `github_deploy_key.pub` ← المفتاح العام (يوضع في السيرفر).

> هذا المفتاح مختلف عن Deploy Key الذي يستعمله السيرفر لسحب الكود من GitHub. لا تخلط بينهما.

### 4. إضافة المفتاح العام إلى cPanel

**الطريقة أ (cPanel):** Security ← SSH Access ← Manage SSH Keys ← Import Key
- Name: `github_actions`
- الصق محتوى `github_deploy_key.pub` في خانة Public Key ← Import
- ثم من القائمة اضغط **Manage** بجانب المفتاح ← **Authorize**.

**الطريقة ب (من SSH):**

```bash
mkdir -p ~/.ssh && chmod 700 ~/.ssh
echo "ssh-ed25519 AAAA...محتوى الملف .pub... github-actions-deploy" >> ~/.ssh/authorized_keys
chmod 600 ~/.ssh/authorized_keys
```

اختبر من جهازك:

```bash
ssh -i github_deploy_key -p 5804 fkserart@solaris.octenium.net "echo ok"
```

### 5. الحصول على بصمة السيرفر (known_hosts)

```bash
ssh-keyscan -p 5804 solaris.octenium.net
```

انسخ **كل** الأسطر الناتجة (تبدأ بـ `[solaris.octenium.net]:5804 ...`).

### 6. إضافة الأسرار في GitHub (Environment لكل عميل)

في المستودع: **Settings ← Environments ← New environment**، واسم البيئة **بالضبط** مثل اسمها في الجدول أعلاه (`zakawatt` أو `wiffak`). ثم داخل البيئة:

**Environment secrets** ← Add secret:

| الاسم | zakawatt | wiffak |
|---|---|---|
| `SSH_PRIVATE_KEY` | محتوى المفتاح الخاص لهذا السيرفر | محتوى المفتاح الخاص لهذا السيرفر |
| `SSH_HOST` | `solaris.octenium.net` | `141.95.169.63` |
| `SSH_PORT` | `5804` | `5804` |
| `SSH_USER` | `fkserart` | `softel` |
| `SSH_KNOWN_HOSTS` | ناتج `ssh-keyscan -p 5804 solaris.octenium.net` | ناتج `ssh-keyscan -p 5804 141.95.169.63` |

**Environment variables** ← Add variable:

| الاسم | zakawatt | wiffak |
|---|---|---|
| `DEPLOY_TARGET` | `zakawatt` | `wiffak` |
| `DEPLOY_PATH` | `inventaire_backend` | `wiffak_inventaire_backend` |
| `SERVER_PHP_BIN` | `/opt/alt/php83/usr/bin/php` | (اتركه فارغاً: `php` هناك هو 8.3) |
| `HEALTHCHECK_URL` | `https://inventaire.zakawatt.com/api/test` | `https://wiffak.softel.dz/api/test` |

- `DEPLOY_TARGET` **إلزامي** ويجب أن يساوي اسم البيئة. هذا حماية: إذا نسيت إعداد بيئة، يتوقف النشر عليها ولا يُرسل الكود إلى سيرفر خاطئ.
- ضع كل شيء **داخل البيئة** وليس في Repository secrets. GitHub يستعمل قيمة المستودع إذا غابت قيمة البيئة، فقد يأخذ عميل بيانات عميل آخر. لذلك **بعد** إنشاء بيئة `zakawatt` انقل إليها الأسرار والمتغيرات القديمة، ثم احذفها من تبويب Repository (ما عدا `DEPLOY_MODE` إن وُجد).
- يمكنك استعمال مفتاح SSH مختلف لكل سيرفر (أفضل) أو نفس المفتاح.
- البيئة القديمة `production` لم تعد مستعملة ويمكن حذفها.

بعد ذلك **احذف** ملف المفتاح الخاص من جهازك أو احفظه في مكان آمن. لا ترسله لأي أحد ولا تضعه في المستودع.

### 7. (اختياري) موافقة يدوية قبل النشر

Settings ← Environments ← اختر البيئة ← Required reviewers ← أضف حسابك. عندها ينتظر النشر على هذا العميل ضغطك على Approve. (حالياً لا موافقة: النشر تلقائي على الاثنين.)

---

## كيف تنشر

كل `push` أو دمج Pull Request في **`main`** = اختبارات، ثم نشر على **كل** السيرفرات. العمل غير المكتمل يبقى في فروع أخرى (تُختبر فقط ولا تُنشر).

يدوياً: تبويب **Actions** ← `ci-cd` ← **Run workflow** ← الفرع `main`، وفي خانة `target` اكتب `all` أو اسم عميل واحد (`wiffak` مثلاً) لنشره وحده.

تابع التقدم في تبويب **Actions**: ستجد مهمة `Deploy to zakawatt` ومهمة `Deploy to wiffak`، وكل خطوة من السكربت تظهر في سجلها.

---

## إضافة عميل جديد (سيرفر جديد بنفس الـ backend)

1. **على السيرفر الجديد:** الخطوات 1 و 2 أعلاه: PHP ≥ 8.3، composer، Deploy Key لسحب الكود، `git clone` في مجلد خارج `public_html`، `composer install --no-dev`، `.env` بقاعدة بيانات العميل ومفاتيح **جديدة** (`APP_KEY` و `APP_API_KEY` لا تُنسخ من عميل آخر)، `php artisan migrate --force` أول مرة، Document Root على `<المجلد>/public`، و SSL.
2. **مفتاح SSH:** الخطوات 3 و 4 و 5 لهذا السيرفر.
3. **GitHub:** بيئة جديدة باسم العميل (مثلاً `client3`) بنفس الأسرار والمتغيرات في الخطوة 6.
4. **الكود:** أضف الاسم إلى السطر `DEPLOY_TARGETS` في `.github/workflows/ci-cd.yml`:
   ```yaml
   DEPLOY_TARGETS: '["zakawatt", "wiffak", "client3"]'
   ```
   ثم ادمج في `main`؛ هذا الدمج ينشر على الجميع، ومنهم العميل الجديد.
5. **تطبيقات Flutter:** للعميل build خاص من تطبيق Android و Windows، فيه `env.json` يشير إلى رابطه (`https://<الدومين>/api`) و `APP_API_KEY` الخاص به.

### إعداد wiffak الآن (مرة واحدة)

على سيرفر Softel (`ssh softel`):

```bash
# Deploy Key للسحب من GitHub: ssh-keygen ثم أضف .pub في GitHub ← Settings ← Deploy keys (قراءة فقط)
cd ~ && git clone git@github.com:khaledbouhoun/inventaire-backend.git wiffak_inventaire_backend
cd ~/wiffak_inventaire_backend
composer install --no-dev --optimize-autoloader
cp .env.example .env     # ثم عدّل: APP_URL=https://wiffak.softel.dz و DB_* لقاعدة wiffak و APP_API_KEY جديد
php artisan key:generate
php artisan migrate --force
git config core.fileMode false
git status               # يجب ألا يظهر أي ملف معدّل
```

إذا أضاف cPanel سطر PHP في `public/.htaccess` (عند اختيار PHP 8.3 للدومين)، سيظهر الملف معدّلاً ويرفض السكربت النشر. احتفظ بسطر cPanel وأخبر git أن يتجاهل الملف، كما على سيرفر zakawatt:

```bash
git update-index --skip-worktree public/.htaccess
```

ثم من جهازك: مفتاح GitHub Actions لهذا السيرفر (الخطوات 3 و 4)، و `ssh-keyscan -p 5804 141.95.169.63`، ثم بيئة `wiffak` في GitHub (الخطوة 6).

**الترتيب مهم:** أنشئ البيئتين `zakawatt` و `wiffak` كاملتين **قبل** دمج هذا التعديل في `main`. إذا نقصت بيئة، يتوقف النشر عليها بأمان (لا يتغير شيء في ذلك السيرفر)، ويستمر النشر على الآخر.

## إذا لم يستطع GitHub الاتصال بالسيرفر (الخطة البديلة)

بعض الاستضافات المشتركة تحجب SSH من عناوين GitHub. يظهر ذلك كفشل في خطوة **Test the SSH connection**. الحلول:

1. اطلب من دعم Octenium السماح بـ SSH على المنفذ 5804 من عناوين GitHub Actions (القائمة في `https://api.github.com/meta` تحت `actions`)، أو
2. **وضع السحب (pull):** السيرفر هو من يسحب الكود:
   - في GitHub Variables أضف `DEPLOY_MODE` = `pull`. عندها بعد نجاح الاختبارات على `main` يحدّث GitHub الفرع `deploy-verified` فقط. (هذا الوضع يشمل كل السيرفرات: ضع الـ cron على كل سيرفر بمجلده.)
   - في cPanel ← Cron Jobs، أضف (كل 5 دقائق):

```bash
mkdir -p ~/.deploy
```

```
*/5 * * * * PHP_BIN=/opt/alt/php83/usr/bin/php bash $HOME/inventaire_backend/scripts/deploy/cron-pull.sh $HOME/inventaire_backend >> $HOME/.deploy/cron.log 2>&1
```

   السكربت ينشر بنفس الخطوات (نسخة احتياطية، migrate، cache). إذا فشل نشر commit معيّن لا يعيد المحاولة تلقائياً؛ السجل في `~/.deploy/cron.log`.

## الرجوع إلى نسخة سابقة

```bash
cd ~/inventaire_backend
git log --oneline -5                         # اختر الـ commit السابق
/opt/alt/php83/usr/bin/php artisan down
git checkout -B deploy <commit>
/opt/alt/php83/usr/bin/php ~/composer.phar install --no-dev --optimize-autoloader
/opt/alt/php83/usr/bin/php artisan config:cache && /opt/alt/php83/usr/bin/php artisan route:cache
/opt/alt/php83/usr/bin/php artisan up
```

الـ migrations الحالية كلها إضافية (لا تحذف شيئاً)، لذلك الكود القديم يعمل عادة مع القاعدة الجديدة. لاسترجاع قاعدة البيانات نفسها:
`zcat ~/backups/inventaire_backend/<الملف>.sql.gz | mysql -u <user> -p <database>` (فقط بعد التأكد، لأنه يمسح ما تغيّر بعد النسخة).

</div>
