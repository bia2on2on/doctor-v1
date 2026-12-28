# استراتژی نگهداری فایل پزشکی — CPMS

نسخه 1.1 | 2026-09-06 | فاز 7 — **پیاده‌سازی شده در F5** (LocalFileStorage/MedicalFileService/FilesController)

## 1. اصول
- **F-1** هیچ فایل پزشکی **URL عمومی** ندارد. خروجی فقط از `GET /files/{id}/stream` با Permission Check (T-06).
- **F-2** نام فایل روی دیسک تصادفی (sha256 + random) — نام اصلی فقط در DB (`original_filename`).
- **F-3** اعتبارسنجی: `finfo` (MIME واقعی) + Whitelist Extension + حداکثر حجم — Setting `files.max_upload_bytes` (پیش‌فرض ۱۰MB مطابق settings-reference؛ سقف نام‌گذاری MB در خطا گزارش می‌شود). عدم انطباق → `CLINIC_FILE_INVALID` (بدون ذخیره).
- **F-4** هر Read/Download فایل `doctor_private` یا `lab_result` → Audit `FILE_READ` (T-04/T-14).
- **F-5** حذف = Soft Delete (`deleted_at`)؛ پاک‌سازی فیزیکی فقط با Job طبق Retention + Approval.

## 2. چیدمان فیزیکی
```
/var/www/clinic-storage/            ← خارج از DocumentRoot
└── {clinic_id}/
    └── {stored_filename[:2]}/
        └── {stored_filename}.{ext}   ← مثال: a3/f9/a3f9...c2.pdf
wp-content/uploads/clinic/          ← فقط Previewهای سبک (اختیاری) با .htaccess deny
```
- **OD-7 (به‌روزرسانی Phase 1A):** ریشهٔ پیش‌فرض دیگر `wp-content/clinic-files/` نیست. پیش‌فرض `PrivateStorageLocation::path('clinic-files')` است — یعنی `CPMS_PRIVATE_STORAGE_DIR` یا `dirname(ABSPATH)/cpms-private/clinic-files` — که **بیرون از DocumentRoot** می‌افتد و اصلاً URLی ندارد.
- مسیر پایه با Setting `files.storage_path` (مطلق) قابل تغییر است و در هر Request تازه خوانده می‌شود، **ولی Fail-Closed است**: اگر مسیر داخل DocumentRoot باشد، `LocalFileStorage::__construct()` استثنای `StorageConfigurationException` با کد `CLINIC_STORAGE_INSIDE_WEBROOT` می‌دهد و هیچ fallback بی‌صدایی به مسیر امن انجام نمی‌شود. مقایسه روی `realpath` است، پس Symlink هم دنبال می‌شود.
- `wp-content/clinic-files/` فقط **ریشهٔ قدیمی** است: مهاجرت idempotent آن را به‌عنوان **مبدأ فقط‌خواندنی** می‌خواند. گاردهای `.htaccess` + `web.config` + `index.php` خالی روی آن باقی می‌مانند به‌عنوان Defense in Depth تا مهاجرت کامل شود. **نکته Nginx:** `.htaccess` اثر ندارد — تا پایان مهاجرت، دسترسی `wp-content/clinic-files/` باید در خود تنظیمات Nginx بسته شود (`location ^~ /wp-content/clinic-files/ { deny all; return 404; }`).
- **رمزنگاری:** سطح V1 = محافظت ساختاری (خارج webroot + نام تصادفی + ACL) + رمزنگاری دیسک سرور. رمزنگاری هر فایل در این نسخه پیاده‌سازی نشده است.

## 3. جریان Upload
```
Client ──multipart──▶ API /files
  1) Auth + Capability + Data-Access (patient)
  2) RateLimit (10/hr)
  3) finfo MIME ∈ Whitelist؟ Extension متناظر؟ Size ≤ Max؟
  4) (V1.5) ClamAV Scan
  5) ذخیره با نام تصادفی + INSERT metadata
  6) Audit FILE_UPLOADED
```

## 4. جریان Download/Stream
```
GET /files/{id}/stream
  1) Auth + Capability + Data-Access (patient ownership / doctor / secretary→patient_visible)
  2) اگر حساس: Audit FILE_READ
  3) X-Sendfile/X-Accel-Redirect (اگر موجود) یا PHP ReadFile (با Read Time Limit)
  4) Header: Content-Type واقعی، Content-Disposition: attachment; filename="<اسلیمی>"
```

## 5. Preview
- تصویر: thumbnail کوچک (بدون PHI در URL — از همان Stream با size) برای لیست‌ها.
- PDF: نمایش در کلاینت (Blob از Stream)؛ **نه** URL مستقیم.

## 6. مهاجرت/گسترش
- `StorageDriver` interface: `LocalDriver` (V1) → `S3/MinIO Driver` (V2) — بدون تغییر Domain.
- Backup: فایل‌ها بخشی از برنامه بکاپ (docs/backup).
