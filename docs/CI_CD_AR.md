<div dir="rtl">

# النشر التلقائي (CI/CD) للـ Backend على سيرفر cPanel

## كيف يعمل

1. عند كل `push` أو Pull Request على أي فرع، يشغّل GitHub Actions الاختبارات مرتين: مرة على SQLite ومرة على MySQL 8 (مثل السيرفر).
2. عند `push` على الفرع **`main`** ونجاح كل الاختبارات، يتصل GitHub بالسيرفر عبر SSH ويشغّل `scripts/deploy/deploy.sh` الذي يقوم بما يلي:
   - يتحقق: وجود `.env`، عدم وجود تعديلات يدوية على ملفات المشروع في السيرفر، PHP ≥ 8.3، وجود composer و mysqldump.
   - `php artisan down` (وضع الصيانة؛ الهواتف تحتفظ ببياناتها وتعيد المحاولة لاحقاً).
   - **نسخة احتياطية** من قاعدة البيانات بـ `mysqldump` في `~/backups/inventaire_backend/` (يحتفظ بآخر 15 نسخة) ويتحقق أنها كاملة.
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

### 6. إضافة الأسرار في GitHub

في المستودع: **Settings ← Secrets and variables ← Actions**

تبويب **Secrets** ← New repository secret:

| الاسم | القيمة |
|---|---|
| `SSH_PRIVATE_KEY` | كل محتوى الملف `github_deploy_key` (من `-----BEGIN` إلى `-----END`) |
| `SSH_HOST` | `solaris.octenium.net` |
| `SSH_PORT` | `5804` |
| `SSH_USER` | `fkserart` |
| `SSH_KNOWN_HOSTS` | ناتج `ssh-keyscan` من الخطوة 5 |

تبويب **Variables** ← New repository variable:

| الاسم | القيمة |
|---|---|
| `SERVER_PHP_BIN` | `/opt/alt/php83/usr/bin/php` |
| `DEPLOY_PATH` | `inventaire_backend` |
| `HEALTHCHECK_URL` | `https://inventaire.zakawatt.com/api/test` |

(`COMPOSER_BIN` غير ضروري إذا كان composer في `~/composer.phar`.)

بعد ذلك **احذف** ملف `github_deploy_key` من جهازك أو احفظه في مكان آمن. لا ترسله لأي أحد ولا تضعه في المستودع.

### 7. (اختياري) موافقة يدوية قبل كل نشر

Settings ← Environments ← `production` (اسم البيئة، يظهر بعد أول تشغيل) ← Required reviewers ← أضف حسابك. عندها ينتظر النشر ضغطك على Approve.

---

## كيف تنشر

النشر يتم تلقائياً عند كل `push` على **`main`** بعد نجاح الاختبارات.

**أول مرة:** ملف الـ workflow موجود حالياً في الفرع `claude/zealous-mendel-y1wava` فقط، ولن يعمل على `main` حتى تدمجه. أكمل الإعداد (الخطوات 1 إلى 6) **قبل** الدمج، لأن الدمج نفسه يبدأ أول نشر:

```bash
git checkout main
git pull
git merge claude/zealous-mendel-y1wava
git push origin main
```

بعد ذلك، كل `push` أو دمج Pull Request في `main` = نشر على السيرفر. العمل غير المكتمل يبقى في فروع أخرى (تُختبر فقط ولا تُنشر).

أو يدوياً: تبويب **Actions** ← `ci-cd` ← **Run workflow** ← اختر `main`.

تابع التقدم في تبويب **Actions**. كل خطوة من السكربت تظهر في السجل.

---

## إذا لم يستطع GitHub الاتصال بالسيرفر (الخطة البديلة)

بعض الاستضافات المشتركة تحجب SSH من عناوين GitHub. يظهر ذلك كفشل في خطوة **Test the SSH connection**. الحلول:

1. اطلب من دعم Octenium السماح بـ SSH على المنفذ 5804 من عناوين GitHub Actions (القائمة في `https://api.github.com/meta` تحت `actions`)، أو
2. **وضع السحب (pull):** السيرفر هو من يسحب الكود:
   - في GitHub Variables أضف `DEPLOY_MODE` = `pull`. عندها بعد نجاح الاختبارات على `main` يحدّث GitHub الفرع `deploy-verified` فقط.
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
