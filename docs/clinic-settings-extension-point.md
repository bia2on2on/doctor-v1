# نقطهٔ توسعهٔ تنظیمات مطب (P1)

این سند قرارداد مشترکی است که بستهٔ P1 برای بسته‌های موازی P2 (پرونده/مالی/ظاهر) و
P3 (پیامک/ورود و نگهداری/«مطب‌ها») گذاشته است. هر بسته‌ای که یک بخش تنظیمات
می‌خواهد، بدون دست‌زدن به فایل‌های مشترک، همین دو فراخوانی را انجام می‌دهد.

## فایل‌های مشترکِ P1 (مالک: P1)

- `src/Application/Clinic/ClinicSettingsService.php` — نویسندهٔ مشترک: فهرست سفید
  کلیدها، اعتبارسنجی، دروازهٔ مجوز، یک `set_many` اتمی، ممیزی `SETTING_UPDATE`.
- `src/Admin/ClinicSettingsPage.php` — فرم مشترک، nonce، اعلان فارسی، بازگشت به همان بخش.
- `src/Application/Clinic/ClinicSettingsException.php` — کدهای امتناع و پیام فارسی.

بسته‌های دیگر این سه فایل را بازنویسی نمی‌کنند؛ فقط ثبت‌نام می‌کنند.

## ۱) بخش با کلیدهای عددی/متنی (مسیر کوتاه)

```php
ClinicSettingsService::register_group(
    'files', // slug بخش؛ با sanitize_key پاک می‌شود
    [
        'label'       => 'پرونده و فایل‌ها',
        'description' => 'محدودیت فایل این مطب.',
        'fields'      => [
            'files.max_upload_bytes' => [
                'label' => 'حجم هر فایل (بایت)',
                'help'  => 'فایل بزرگ‌تر پذیرفته نمی‌شود.',
                'type'  => 'int',      // int | bool | enum | text
                'min'   => 1024,
                'max'   => 104857600,
                'unit'  => 'بایت',
            ],
        ],
    ]
);
```

پس از این ثبت‌نام، «تنظیمات ← پرونده و فایل‌ها» خودکار فرم می‌گیرد: مرور بخش‌های
`MenuNavigation::settings()` با `ClinicSettingsPage::owns()` می‌بیند که این بخش
نویسنده دارد و بدنهٔ فرم عمومی را چاپ می‌کند. بازهٔ پذیرش همان `min`/`max` است که
همین‌جا اعلام شده؛ هیچ بازهٔ پنهانی روی کلیدهای بسته‌های دیگر اعمال نمی‌شود (تنها
سقف نوبت بیمار در سرویس نوبت‌دهی، بی‌توجه به مقدار ذخیره‌شده، ۱..۲۰ کلیمپ
می‌شود).

قواعد ثبت‌نام (همه در زمان ثبت خطا می‌دهند، نه در زمان ذخیره):

- `practice` و `booking` رزرو شده‌اند و بازنویسی نمی‌شوند.
- کلید تکراری (در همان بسته یا در بخش‌های موجود) پذیرفته نمی‌شود.
- کلیدهای تلمتری (`jobs.last_tick_at`، `backup.last_run_at`، `sms.last_test`)
  هرگز از هیچ صفحه‌ای نوشتنی نیستند.
- اگر فرم کلیدهای بخش را ناقص بفرستد، هیچ‌چیز نوشته نمی‌شود (اتمی بودن فرم).

## ۲) بخش با بدنهٔ اختصاصی (فایل، پیش‌نمایش، جدول)

```php
ClinicSettingsPage::register_renderer( 'files', static function ( int $clinic_id ): void {
    // بدنهٔ خودت را چاپ کن؛ فرم/نونس/اعلان را خودت بگذار.
} );
```

`register_renderer` فقط نمایش را عوض می‌کند؛ نوشتن همچنان باید از
`ClinicSettingsService::update()` بگذرد تا مجوز، اعتبارسنجی و ممیزی یک‌جا بماند.

## قرارداد نوشتن (برای همهٔ بخش‌ها یکسان)

`ClinicSettingsService::update( int $actor_user_id, int $clinic_id, string $section, array $input )`

1. کاربر وارد شده باشد (`AUTH_REQUIRED`)،
2. `clinic_id` صریح و معتبر باشد (`SCOPE_REQUIRED`) — هیچ مطب پیش‌فرضی حدس زده نمی‌شود،
3. مجوز `cpms_config` در همان مطب با عضویت فعال (`PERMISSION_DENIED`)،
4. مرحلهٔ مجوز `OP_SETTINGS_WRITE` اجازه بدهد (`LICENSE_BLOCKED`)،
5. کلیدها در فهرست سفید همان بخش باشند (`UNKNOWN_KEY`)،
6. مقدارها در بازه باشند (`VALIDATION` با خطای هر فیلد)،
7. همه با هم در یک تراکنش نوشته شوند؛ مقدار بی‌تغییر باعث نوشتن و ممیزی نمی‌شود.

خروجی: `['section' => …, 'clinic_id' => …, 'changed' => list<string>, 'noop' => bool]`.

## وضعیت فعلی P1

- «اطلاعات مطب»: نام/نشانی/تلفن از `ClinicProfileService::updateProfile()` (ردیف
  `cpms_clinics`)؛ slug و منطقهٔ زمانی فقط خواندنی.
- «نوبت‌دهی»: `booking.min_lead_hours`، `booking.max_future_days`،
  `booking.cancel_deadline_hours`، `booking.reschedule_deadline_hours`،
  `booking.max_active_appointments_per_account`.
- مدت و ظرفیت نوبت روی این صفحه نوشتنی نیست، چون مقدار مؤثر در ردیف‌های اسلات
  است و نوبت‌های ثبت‌شده Snapshot خودشان را نگه می‌دارند؛ صفحه همین را به فارسی
  توضیح می‌دهد و مقدار پیش‌فرض را فقط نشان می‌دهد.
