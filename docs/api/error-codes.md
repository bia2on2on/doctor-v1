# Error Codes Registry — CPMS

نسخه 1.0 | 2026-09-05 | مرجع: **ADR-0019** (تأیید نهایی کارفرما) | هر Endpoint جدید **باید** Error Codeهایش را در همین فهرست ثبت کند.

## قواعد

- Format: `CLINIC_{DOMAIN}_{DETAIL}` — Uppercase Snake_Case.
- کدها **Stable** و machine-readable هستند؛ تغییر Code = **Breaking Change** (فقط در ریلیزهای Major با اعلان).
- **`code`** = ثابت ماشین‌خوان (API/Log/Monitoring) — **`message`** = متن فارسی کاربر (بدون جزئیات فنی).
- HTTP Statuss استاندارد: `400` validation · `401` unauthenticated · `403` forbidden/nonce · `404` not-found (به‌عنوان 403 for IDOR) · `409` conflict · `422` business-rule · `429` rate/lockout · `502` provider-downstream · `503` service-unavailable · `500` internal.
- **Envelope (روتین F3):** در پاسخ REST، خودِ `code` top-level همان ثابت `CLINIC_*` است (`{"code":"CLINIC_*","message":"...","data":{"status":<http>,...}}`) — از نسخه F3 به بعد هیچ کد snake-case مشتق‌شده (`cpms_clinic_*`) در سطح top-level وجود ندارد. خطاهای اعتبارسنجی پارامتر توسط خود WP REST قبل از رسیدن به Handler ممکن است با کدهای بومی `rest_missing_callback_param`/`rest_invalid_param` (و در Cookie-Auth با Nonce اشتباه: `rest_cookie_invalid_nonce`) برگردند — اینها خارج از Registry ما هستند (قرارداد §0).

## Auth / OTP (بیمار)

| Code | HTTP | Meaning |
|---|---|---|
| `CLINIC_MOBILE_INVALID` | 400 | شماره موبایل نامعتبر/فرمت اشتباه |
| `CLINIC_OTP_COOLDOWN` | 429 | فاصله ارسال‌ها کمتر از Cooldown است |
| `CLINIC_OTP_DAILY_LIMIT` | 429 | سقف روزانه ارسال OTP تمام شده |
| `CLINIC_OTP_INVALID` | 400 | کد ارسالی نادرست است |
| `CLINIC_OTP_EXPIRED` | 400 | کد منقضی شده است |
| `CLINIC_OTP_LOCKED` | 429 | قفل موقت به‌دلیل تلاش‌های نادرست/سوءاستفاده |

## REST (عمومی)

| Code | HTTP | Meaning |
|---|---|---|
| `CLINIC_INVALID_NONCE` | 403 | Nonce نامعتبر (CSRF) |
| `CLINIC_UNAUTHORIZED` | 401 | Session/Authentication معتبر نیست |
| `CLINIC_PERMISSION_DENIED` | 403 | Capability کافی وجود ندارد |
| `CLINIC_RATE_LIMITED` | 429 | Rate Limit (تلاش‌های تکراری موقتاً محدود) |
| `CLINIC_VALIDATION_FAILED` | 400/422 | اعتبارسنجی ورودی ناموفق (جزئیات در `data.errors`) — برای رزرو: `400` پروفایل/موبایل ناقص یا بیمار غیرفعال یا تداخل موبایلِ تکراری، `422` انتخاب بیمار نامعتبر/بین-Clinic/غیرمرتبط |
| `CLINIC_SELECTION_REQUIRED` | 422 | برای پروفایل بیمار: بیش از یک پیوند فعال و معتبر وجود دارد و `link_id` صریح ارسال نشده است؛ fallback به primary/اولین رکورد ممنوع است |
| `CLINIC_NOT_FOUND` | 404/403 | مورد موجود نیست (برای Entityهای Patient به‌عنوان 403) |
| `CLINIC_INVALID_TRANSITION` | 409 | Transition نامعتبر در State Machine (شامل تکرار/Double Complete) |
| `CLINIC_POLICY_VIOLATION` | 409 | نقض Policy کسب‌وکار (لغو/جابه‌جا خارج از بازه مجاز) |
| `CLINIC_OVERPAYMENT` | 422 | مبلغ پرداخت بیش از باقیمانده فاکتور |
| `CLINIC_IDEMPOTENCY_REPLAY` | 200 | **در حالتِ بازپخش** — یعنی ردیفِ `done` **دارای بدنه** و عبور از پیش‌بررسیِ همان مسیر — پاسخِ **ذخیره‌شده** بازمی‌گردد و خطا نیست؛ ردیفِ `pending` یا `done` بدونِ بدنه بازپخش نیست و ۴۰۹ می‌گیرد (ردیفِ `CLINIC_DUPLICATE_IN_FLIGHT`). **تفکیکِ مسیرها (۲۰۲۶-۱۱-۱۰؛ بازبینی‌شده):** در جدولِ `cpms_idempotency_keys` — `POST /booking/confirm` (`booking/confirm`)، `POST /appointments/{id}/reschedule` (`booking/reschedule`) و ذخیرهٔ صفحهٔ دست‌خط (`handwriting/page`) — بدنهٔ ذخیره‌شده بدونِ نشانگرِ اضافی و با همان کدِ ذخیره‌شده (در عمل ۲۰۰) بازمی‌گردد؛ استثنا: در `booking/confirm` اگر Hold قبلاً `converted` شده باشد پاسخ **پیش از** Idempotency از نمای تازهٔ نوبتِ فعال می‌آید و بدنهٔ ذخیره‌شده نیست (`BookingService.php:842-849`). در D13 (ثبتِ پرداخت) بدنه **بازساخته** می‌شود و این کد به‌صورتِ `code` در سطحِ بالای یک پاسخِ موفقِ 200 همراهِ `idempotent_replay: true` می‌آید — یعنی `message`/`data` پاکتِ خطا را ندارد و مصرف‌کننده نباید آن را خطا تلقی کند. |
| `CLINIC_FILE_INVALID` | 400 | فایل آپلود‌شده نامعتبر (MIME/اندازه/نوع) |
| `CLINIC_CONFLICT` | 409 | Conflict نگارشی (مثلاً Handwriting: `client_revision` ≠ `version` سرور) |
| `CLINIC_DB_SCHEMA_PENDING_UNSUPPORTED_ENGINE` | 503 | سایتِ از-پیش-فعال روی موتور دیتابیسِ خارج از مجموعهٔ مجاز قرار گرفته و مهاجرتِ schema در انتظار است — فقط caller دارای capability `manage_options` این کدِ دقیق را می‌گیرد؛ مسیرهای بالینی موقتاً متوقف‌اند (پاسخ بدون دادهٔ بیمار) |
| `CLINIC_SERVICE_UNAVAILABLE` | 503 | پاسخِ خنثی برای همهٔ callerهای دیگر، شامل کاربرِ واردشدهٔ غیرمدیر و ناشناس، وقتی runtime موقتاً متوقف است؛ علت و جزئیاتِ موتور/محیط را افشا نمی‌کند |
| `CLINIC_INTERNAL_ERROR` | 500 | خطای پیش‌بینی‌نشده سرور (جزئیات فنی فقط در Log — نه در Response) |

## Slots / Booking (F1/F2/F3)

| Code | HTTP | Meaning |
|---|---|---|
| `CLINIC_BOOKING_BUSY` | 503 | شکست خواندن محافظت‌شدهٔ پایگاه‌داده در رزرو (از جمله خواندن قفل یا خواندن غیرقفل‌شده). پیام: «سامانه موقتاً مشغول است؛ لطفاً دوباره تلاش کنید.» در Confirm، تراکنش بازگردانده می‌شود و Hold فعال آزاد نمی‌شود؛ تا پیش از انقضای طبیعی، با همان `Idempotency-Key` دوباره تلاش کنید. منبع: `BookingService::LOCK_BUSY_CODE`, `LOCK_BUSY_TEXT`, `assert_read_succeeded`, `confirm`. |
| `CLINIC_PATIENT_SELECTION_REQUIRED` | 422 | انتخاب بیمار برای رزرو الزامی است (N>1 بدون `patient_id`) — pre-Hold/calacity |
| `CLINIC_SLOT_TAKEN` | 409 | اسلات در لحظه Claim گرفته شده است (Concurrency conflict) |
| `CLINIC_HOLD_EXPIRED` | 422 | Hold منقضی شده است |
| `CLINIC_DUPLICATE_IN_FLIGHT` | 409 | Idempotency: عملیات هم‌نام در حال انجام است |
| `CLINIC_DUPLICATE_APPOINTMENT` | 409 | نوبت تکراری (Retry/Double Submit با Idempotency-Key شناخته‌شده → پاسخ Origin، 200) |
| `CLINIC_DUPLICATE_ACTIVE_VISIT` | 409 | بیمار ویزیت Active دارد (قانون واحد Active Visit) |
| `HAS_ACTIVE_VISIT` | 409 | لغو/جابه‌جایی نوبت رد می‌شود — آن نوبت ویزیتِ واقعاً فعال دارد (I-3) |
| `CLINIC_DURATION_INVALID` | 400 | مدت نوبت نامعتبر (نه در جدول مجازها) |
| `CLINIC_INVALID_APPOINTMENT_STATE` | 409 | نوبت در وضعیت غیرقابل Check-in است (لغو/جابه‌جایی/تکمیل) |
| `CLINIC_RECALL_LIMIT_REACHED` | 409 | سقف فراخوان مجدد (queue.max_recalls) پر شده است |

## Finance (F1/F6)

| Code | HTTP | Meaning |
|---|---|---|
| `CLINIC_NOT_SETTLED` | 409 | خروج (Checkout) با فاکتور تسویه‌نشده — V14؛ data: `open_invoices`, `balance` |
| `CLINIC_VOID_WINDOW_EXPIRED` | 409 | ابطال پرداخت خارج از بازه مجاز (پیش‌فرض همان روز ثبت — P2) |
| `CLINIC_INVOICE_NOT_MODIFIABLE` | 409 | عمل روی فاکتور نهایی‌شده (`paid`/`voided`) — M-6 |
| `CLINIC_ADJUSTMENT_EXCEEDS` | 422 | تخفیف/حساب بیشتر از مبلغ مجاز |
| `CLINIC_ADJUSTMENT_INVALID` | 400 | مقدار Adjust نامعتبر |
| `CLINIC_DISCOUNT_EXCEEDS` | 422 | تخفیف بیشتر از مبلغ آیتم |
| `CLINIC_ITEM_DISCOUNT_INVALID` | 400 | تخفیف آیتم نامعتبر |
| `CLINIC_INVOICE_ITEM_INVALID` | 400 | آیتم فاکتور نامعتبر |
| `CLINIC_PAYMENT_AMOUNT_INVALID` | 400 | مبلغ پرداخت نامعتبر |
| `CLINIC_PAYMENT_REFUNDED` | 409 | پرداخت قبلاً بازپرداخت شده است؛ اصلاح یا ابطال آن مجاز نیست و مانده باید از مسیر بازپرداخت برگردانده شود |
| `CLINIC_RECEIPT_NOT_ELIGIBLE` | 409 | رسید در دسترس نیست؛ بازپرداخت یا شواهد اصلاح/تسویه نامنظم قابل چاپ ایمن نیست (data: `reason`) |
| `CLINIC_REFUND_CLAIM_RACE` | 409 | کلید بازپرداخت هم‌زمان است یا نتیجه نامشخص است؛ همان کلید را دوباره ارسال کنید |
| `CLINIC_IDEMPOTENCY_KEY_REUSED` | 422 | این Idempotency-Key قبلاً با پرداخت، مبلغ، دلیل یا نسخهٔ مشخصات دیگری استفاده شده است |
| `CLINIC_IDEMPOTENCY_SPEC_UNAVAILABLE` | 500 | نسخهٔ مشخصات ذخیره‌شدهٔ این بازپرداخت در این سرویس در دسترس نیست؛ کلید جدید ایجاد نکنید |

## SMS (F2.5)

| Code | HTTP | Meaning | Retry-able? |
|---|---|---|---|
| `CLINIC_SMS_NOT_CONFIGURED` | 503 | Provider تنظیم نشده است | — |
| `CLINIC_SMS_PROVIDER_UNKNOWN` | 500 | Provider نامعتبر | — |
| `CLINIC_SMS_AUTH_METHOD_INVALID` | 500 | روش Auth Provider نامعتبر | — |
| `CLINIC_SMS_EVENT_UNKNOWN` | 400 | Event پیامک شناخته‌نشده | — |
| `CLINIC_SMS_MAPPING_INVALID` | 400 | نگاشت Provider (Endpoint/Response) نامعتبر | — |
| `CLINIC_SMS_MESSAGE_INVALID` | 400 | محتوای پیام نامعتبر | — |
| `CLINIC_SMS_TEMPLATE_INVALID` | 400 | قالب پیامک نامعتبر | — |
| `CLINIC_SMS_TEMPLATE_NOT_SUPPORTED` | 400 | قالب برای Provider فعلی پشتیبانی نمی‌شود | — |
| `CLINIC_SMS_MISSING_VARIABLE` | 400 | متغیر قالب موجود نیست | — |
| `CLINIC_SMS_UNKNOWN_VARIABLE` | 400 | متغیر ناشناخته در قالب | — |
| `CLINIC_SMS_MAX_ATTEMPTS` | 502 | سقف تلاش‌های Provider تمام شده | — |
| `CLINIC_SMS_PROVIDER_UNREACHABLE` | 502 | Provider دسترس‌نیست (Network/Timeout) | ✅ |
| `CLINIC_SMS_RATE_LIMITED` | 502 | Rate Limit سمت Provider | ✅ |
| `CLINIC_SMS_PROVIDER_ERROR` | 502 | خطای 5xx سمت Provider | ✅ |
| `CLINIC_SMS_NO_CREDIT` | 502 | اعتبار Provider تمام است | — |
| `CLINIC_SMS_INVALID_MOBILE` | 502 | Provider شماره را نامعتبر شناخته | — |
| `CLINIC_SMS_ENDPOINT_INVALID` | 500 | Endpoint سفارشی نامعتبر (SSRF/تأیید) | — |
| `CLINIC_SMS_ENDPOINT_UNRESOLVABLE` | 500 | Endpoint resolves نمی‌شود | — |
| `CLINIC_SSRF_BLOCKED` | 500 | هدف توسط SSRL Guard مسدود شده | — |
| `CLINIC_SMS_OTP_NO_RETRY` | — | (Internal) OTP در Queue Retry نمی‌شود (Fast-path) | — |

> `SMS_FAILED` یک **روداد Log** (Operational) است، نه Code خطای API.

## Licensing (F10 — ADR-0023)

| Code | HTTP | Meaning | Retry-able |
|---|---|---|---|
| `CLINIC_LICENSE_BLOCKED` | 503 | لایسنس اجازه عملیات جدید را نمی‌دهد (SUSPENDED/REVOKED/INVALID/UNREACHABLE؛ و در RESTRICTED به‌جز وقتی علتِ داخلیِ آن «انقضای عادی تجاری» = `expired` باشد) — Read/تاریخچه/Export آزاد (spec §16) | — |
| `CLINIC_LICENSE_UNREACHABLE` | 503 | سرویس لایسنس دسترس‌نیست (Network/Timeout/5xx) — قطع شبکه ≠ نامعتبر | ✅ |
| `CLINIC_LICENSE_INVALID` | 503 | سند/امضا نامعتبر یا مربوط به نصب دیگر — با داده‌ی معتبرِ جدید رفع می‌شود | — |
| `CLINIC_LICENSE_ENTITLEMENT` | 403 | Feature شامل سند جاری نیست (fail-closed برای کلید ناشناخته) | — |
| `CLINIC_LICENSE_LIMIT_REACHED` | 409 | سقف مجاز (پزشک/کارمند/شعبه) در سند پر شده — تراکنشی و قطعی | — |
| `CLINIC_LICENSE_ACTIVATION_FAILED` | 403 | کلید مجوز توسط سرور رد شد (401/403) | — |
| `CLINIC_LICENSE_RATE_LIMITED` | 429 | سرور لایسنس Rate Limit — Backoff در Job | ✅ |
| `CLINIC_LICENSE_SERVER_ERROR` | 502 | خطای گذرای سرور لایسنس | ✅ |
| `CLINIC_LICENSE_MALFORMED` | 502 | پاسخ سرور لایسنس ساختار نامعتبر داشت | — |
| `CLINIC_LICENSE_ENDPOINT_INSECURE` | 500 | Endpoint لایسنس باید HTTPS باشد | — |
| `CLINIC_LICENSE_NOT_CONFIGURED` | 500 | آدرس سرور لایسنس تنظیم نشده (عملیات به‌صورت NOT_CONFIGURED ادامه دارد؛ Setup در Health/Admin) | — |
| `CLINIC_LICENSE_NOT_ACTIVATED` | 409 | Refresh بدون فعال‌سازی قبلی (ابتدا Activate با کلید/سند) | — |
| `CLINIC_LICENSE_DOCUMENT_OLDER_THAN_CURRENT` | — | سندِ چسبانده‌شده در صفحهٔ سیستم تاریخِ صدورِ قدیمی‌تر (یا بدونِ تاریخِ صدور) از سندِ ذخیره‌شدهٔ تأییدشده دارد — هیچ نوشتنی انجام نمی‌شود و سند جاری دست‌نخورده می‌ماند؛ فقط پیامِ صفحهٔ مدیریت (کد در REST منتشر نمی‌شود) | — |

> **Phase 16 Slice 1 — `RESTRICTED` علت‌محور است:** «انقضای عادی تجاری» (سندِ امضاشدهٔ معتبری که صرفاً از grace گذشته باشد؛ علتِ داخلیِ مشتق‌شده `expired`) همچنان با همان وضعیتِ expired/restricted/needs-renewal نمایش داده می‌شود، ولی عملیاتِ محافظت‌شدهٔ کسب‌وکارِ جدید را صرفاً به‌خاطرِ پایانِ سالانه مسدود نمی‌کند. سایر علت‌های `RESTRICTED` — پایان پنجرهٔ فعال‌سازی/مهلت مهاجرت، vendor-unreachable/stale، و علتِ غایب/ناشناخته (fail-closed) — همچنان مسدود می‌کنند. `CLINIC_LICENSE_BLOCKED` هر جا Gate واقعاً عملیاتی را رد کند برقرار می‌ماند.

> **Phase 16 Slice 2 — قیدِ دامنهٔ امضاشده:** سندِ امضاشدهٔ معتبری که ادعای `domain` دارد فقط برای دامنهٔ canonical محلی سایت (مشتق از `home_url()`؛ lower-case + حذفِ `www.` پیشرو) معتبر است. عدم‌تطابق — یا ادعای حاضر ولی خالی/غیررشته/غیرقابل‌استفاده — با علتِ داخلیِ `binding_mismatch` و وضعیتِ `RESTRICTED` نگه داشته می‌شود و عملیاتِ محافظت‌شدهٔ کسب‌وکارِ جدید با همان `CLINIC_LICENSE_BLOCKED/503` رد می‌شود؛ در همان حال خواندن/تاریخچه، به‌روزرسانیِ بیمار موجود، لغو/بهداشت، گردش‌کارِ ویزیتِ در جریان، بکاپ/بازیابی، Export/Recovery و توابع امنیتی آزاد می‌مانند و هیچ داده‌ای حذف نمی‌شود. سندِ بدونِ ادعای دامنه = legacy/unbound با رفتار قبلی (پیش از این اسلایس). هیچ کدِ خطای API جدیدی اضافه نشد: `binding_mismatch` یک علتِ داخلیِ وضعیت است و کدِ خطای همان `CLINIC_LICENSE_BLOCKED` باقی می‌ماند. `install_id` همچنان اجباری و بدون تغییر است و هیچ bypass محلی بر اساس `WP_ENVIRONMENT_TYPE` وجود ندارد.

## Backup / Restore (F10 — spec §22–§25)

| Code | HTTP | Meaning | Retry-able |
|---|---|---|---|
| `CLINIC_BACKUP_INVALID_ID` | 400 | شناسهٔ بکاپ خارج از گرامر امن `[0-9a-z][0-9a-z._-]{3,120}` است | — |
| `CLINIC_BACKUP_EXISTS` | 409 | بکاپی با این شناسه از قبل وجود دارد | — |
| `CLINIC_BACKUP_NOT_FOUND` | 404 | بکاپ/فایل خواسته‌شده یافت نشد | — |
| `CLINIC_BACKUP_IO` | 500 | خطای I/O (mkdir/copy/read) در ساخت/بازیابی بکاپ | — |
| `CLINIC_BACKUP_NO_TABLES` | 500 | هیچ جدول `cpms_*` برای Dump یافت نشد (شکست امن — بکاپ خالی ساخته نمی‌شود) | — |
| `CLINIC_BACKUP_MANIFEST` | 500 | مانیفست نامعتبر/ناقص است (ساختار یا امضای هش) | — |
| `CLINIC_BACKUP_INVALID_PATH` | 400 | مسیر نسبیِ فایل در مانیفست ناامن است (فقط زیرپوشه‌های عادی؛ بدون `..`/مطلق/بک‌اسلش) | — |
| `CLINIC_BACKUP_CONFIRM_REQUIRED` | 409 | Restore نیازمند تأیید صریح (CLI `--yes` / فرم Admin) است؛ از Job خودکار هرگز اجرا نمی‌شود | — |
| `CLINIC_BACKUP_PREFLIGHT_FAILED` | 409 | Preflight Restore رد شد (تمامیت بکاپ یا دسترس‌پذیری DB) — چیزی تغییر نکرده است | — |
| `CLINIC_BACKUP_STORAGE_INSIDE_WEBROOT` | 500 | **OD-9** — ریشهٔ بکاپ فعال داخل DocumentRoot است: نوشتن Fail-Closed رد می‌شود (مسیر ناامن عوض نمی‌شود؛ خواندن به‌عنوان مبدأ legacy مجاز است). Safety Backup پیش از Restore به ریشهٔ خصوصی امن هدایت می‌شود | پس از اصلاح پیکربندی |
| `CLINIC_BACKUP_MIRROR_NOT_CONFIGURED` | 500 | آینه‌سازی S3 درخواست شده ولی پیکربندی استقرار S3 وجود ندارد — هیچ درخواست راه‌دور نمی‌رود | — |
| `CLINIC_BACKUP_MIRROR_LOCAL_INVALID` | 409 | بکاپ محلیِ خواسته‌شده ناموجود است یا از راستی‌آزمایی تثبیت‌شده (شامل sidecar مانیفست) رد می‌شود — Fail-Closed پیش از هر درخواست | — |
| `CLINIC_BACKUP_MIRROR_ENCRYPTION_FAILED` | 500 | رمزنگاری یک شیء با `BackupEncryptionEnvelope` ممکن نشد؛ هیچ plaintext و هیچ درخواستی ارسال نمی‌شود | — |
| `CLINIC_BACKUP_MIRROR_OBJECT_TOO_LARGE` | 413 | اندازه ciphertext از سقف تک‌PUT (4 GiB) بیشتر است — رد پیش از هر درخواست؛ multipart در این فاز وجود ندارد | — |
| `CLINIC_BACKUP_MIRROR_UPLOAD_FAILED` | 502 | پاسخ موفق PutObject دریافت نشد (transport/auth/شبکه)؛ نظافت bounded از اشیاء همین تلاش attempted می‌شود | — |
| `CLINIC_BACKUP_MIRROR_CHECKSUM_MISMATCH` | 500 | اثبات checksum سرویس با digest محلی ciphertext هم‌خوان نیست — شکست صریح، نه تنزل به acknowledged | — |
| `CLINIC_BACKUP_MIRROR_SIZE_MISMATCH` | 500 | endpoint صراحتاً طولی متناقض با اندازه ciphertext محلی اعلام کرده — شکست صریح؛ نبودِ این فیلد هرگز مانعِ VERIFIED نیست | — |
| `CLINIC_BACKUP_MIRROR_RECOVERY_FAILED` | 502 | بازسازی غیرمخربِ آینهٔ دوردست یا preflight موجود شکست خورد؛ هیچ Restore/Apply یا تغییر دادهٔ تولیدی انجام نمی‌شود | — |

## Scope / Multi-Clinic (Phase 2 — ADR-0031)

| Code | HTTP | Meaning | Retry-able |
|---|---|---|---|
| `CLINIC_SCOPE_REQUIRED` | 400 | Clinic فعال قابل تعیین نیست (صفر یا بیش از یک Clinic بدون انتخاب صریح). عملیات Fail-Closed بسته می‌شود — هیچ fallback implicit («کلینیک پیش‌فرض»/«اولین Clinic») وجود ندارد؛ Scope صریح (پارامتر درخواست، Membership کاربر، یا پیکربندی جریان) لازم است | پس از ارائهٔ Scope صریح |

## Update (F10 — ADR-0029)

| Code | HTTP | Meaning | Retry-able |
|---|---|---|---|
| `CLINIC_UPDATE_UNAVAILABLE` | 409 | به‌روزرسانی در لحظهٔ نصب دیگر در دسترس نیست (مانیفست/امضا منقضی یا کانال عوض شده) | — |
| `CLINIC_UPDATE_SOURCE_MISMATCH` | 409 | آدرس بسته با مانیفست امضاشده هم‌خوان نیست | — |
| `CLINIC_UPDATE_IO` | 500 | دانلود/یکپارچگی ممکن نیست (download_url در دسترس نیست) | — |
| `CLINIC_UPDATE_DOWNLOAD_FAILED` | 502 | دانلود بسته از سرور انتشار ناموفق بود | ✅ |
| `CLINIC_UPDATE_INTEGRITY` | 409 | sha256 بسته با مانیفست امضاشده تطابق ندارد — نصب متوقف شد (هرگز بستهٔ تأییدنشده نصب نمی‌شود) | — |

## Rule ثبت کد جدید

1. قبل از Merge هر Feature: کدهای جدید این فایل ثبت شوند (PR بدون ثبت Code = ناقص).
2. هر Code دقیقاً یک HTTP Status دارد (معمولاً).
3. `Retry-able` فقط برای خطاهای Downstream transient.
4. کد در API `message` فارسی دارد؛ جزئیات فنی فقط در Log (`code` + `details`).
