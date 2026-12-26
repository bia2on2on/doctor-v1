# ADR-0032 — باز شدن «ساختمان پزشکان» در ویزارد تک‌گامی راه‌اندازی

| | |
|---|---|
| **وضعیت** | **Accepted** |
| **تاریخ** | 2026-12-24 |
| **تصمیم‌گیر** | کارفرما (Owner requirement)، تأییدشده توسط مدیر فنی — الزام‌آور |
| **نوع** | **Behaviour change ADR** — باز کردن یک گیت بسته، با اختیار صریح و باریک |
| **مرجع‌های مرتبط** | ADR-0031 (`Organization → Clinic → Location` + مجوزدهی Scoped) · ADR-0027 · `docs/onboarding-facility-wizard.md` · `docs/facility-onboarding-matrix.md` |
| **کد مرتبط** | `FacilityTypeCatalog` · `CpmsSetupWizard` · `BuildingSetupRunService` (جدید) · `FacilitySetupService` · `OrganizationClinicProvisioningService` |

---

## Context

تا پیش از این تصمیم، جریان `medical_building` در ویزارد راه‌اندازی **عمداً بسته** بود:

- `FacilityTypeCatalog::flow_supports_provisioning('medical_building')` مقدار `false` برمی‌گرداند.
- `FacilityTypeCatalog::supports_multi_clinic_provisioning()` مقدار `false` برمی‌گرداند.
- ویزارد به‌جای ساخت مطب‌های مستقل، نشانگر `data-cpms-multi-clinic-blocked` را نمایش می‌داد و کاربر را به صفحهٔ «مدیریت ساختمان پزشکان و درمانگاه‌ها» ارجاع می‌داد.
- `saveFinish()` برای این جریان همیشه یک خطای فارسی برمی‌گرداند و `setup.completed` هرگز `true` نمی‌شد.

دلیل بسته بودن، **نبودِ یک اختیارِ مصوب** بود، نه نقص فنی: در کد، همهٔ گام‌های سطحِ `Organization` در `FacilitySetupService` به `assert_organization()` می‌رسیدند که `provisioning->can()` → `authorized()` را صدا می‌زد، و `authorized()` فقط یک عضویتِ فعالِ `organization_manager` را می‌پذیرفت؛ بنابراین یک مدیر وردپرسِ خالص رد می‌شد. این امتناع در `FacilitySetupJourneyTest::testWordPressAdministratorWithoutOrganizationMembershipGetsNothing` تثبیت شده بود و **درست** بود.

نبودِ این اختیار در مأموریت CPMS-20261224-045 به **STOP-P** (نیاز به تصمیم محصول) انجامید. اکنون کارفرما این تصمیم را داده است.

یک سابقهٔ موجود در محصول مسیر درست را نشان می‌داد: `OrganizationManagerBootstrapPage` با توضیح «Owner-approved, one-time bootstrap of the first Organization Manager» فقط بر پایهٔ `current_user_can('manage_options')` کار می‌کند و `bootstrap_owner()` را صدا می‌زند؛ متن خودِ آن صفحه تصریح می‌کند: «نقش مدیر WordPress هیچ دسترسی بالینی، مالی، پروندهٔ بیمار، مطب یا Location ایجاد نمی‌کند.»

---

## Decision

### ۱. اختیار مصوب

**کارفرما (Owner)، تأیید مدیر فنی، 2026-12-24:** «ساختمان پزشکان» در همان ویزارد تک‌گامی راه‌اندازی باز می‌شود.

1. **اختیارِ مصوب:** مدیر وردپرس (WordPress administrator) راه‌اندازی را اجرا می‌کند.
2. **مدیر ساختمان پزشکان صریحاً تعیین می‌شود.**
3. **هر مطب مدیر خودش را دارد.**
4. **هیچ دسترسی بیمارِ خاموشی ایجاد نمی‌شود.**

همان مسیرِ موجودِ `FacilitySetupService` دوباره استفاده می‌شود؛ مسیر موازی ساخته نمی‌شود.

### ۲. سازوکار: یک «اجرای راه‌اندازی ساختمان» صریح، باریک و ممیزی‌شده

اختیارِ جدید به‌صورت یک پارامترِ اختیاریِ انتهایی `?int $run_clinic_id = null` به این‌ها افزوده شد:

- `OrganizationClinicProvisioningService::can()`، `provision_held()`، `designate_clinic_manager()`، `set_clinic_status()`
- `FacilitySetupService::plan()`، `start()`، `add_site()`، `add_clinic()`، `authorize_manager_designation()`، `designate_manager()`، `review()`، `activate()`

وقتی این پارامتر `null` باشد — که فراخوانیِ صفحهٔ موجودِ «راه‌اندازی مرکز چنددرمانگاهی» دقیقاً همین است — رفتار **بایت‌به‌بایت همان رفتار قبلی** است. بنابراین آن صفحه و آزمون‌هایش بدون تغییر می‌مانند و `testWordPressAdministratorWithoutOrganizationMembershipGetsNothing` همچنان سبز است.

وقتی این پارامتر داده شود، `authorized_for_run()` در کنار `authorized()` این‌ها را **همه با هم** می‌سنجد (`administrator_building_run()`):

- کاربرِ عامل، خودِ کاربرِ جاری است (`get_current_user_id()`) — وانمود کردن به حساب دیگری ممکن نیست؛
- `user_can( $actor, 'manage_options' )`؛
- `user_can( $actor, RolesAndCapabilities::CONFIG )`؛
- یک عضویتِ **فعال** در `cpms_clinic_memberships` **همراه با** مجوز `CONFIG` در **همان** Clinicی که ویزاردش باز است — یعنی همان گیتِ خودِ ویزارد، نه یک نقشِ خامِ وردپرس؛
- و آن Clinic واقعاً به **همین** Organization تعلق دارد.

پس اختیار به **یک Organization معین** محدود است و به ساختمانِ بیگانه نمی‌رسد.

هر کنشِ این اجرا یک ردیف ممیزی می‌نویسد با `actor_role = 'wordpress_administrator'` و
`meta.authority = 'owner_approved_wordpress_administrator_building_setup'`، و عملِ `ORGANIZATION_BUILDING_SETUP_RUN`. این شامل ردیف‌های خودِ مسیرِ بازاستفاده‌شده هم می‌شود، تا ممیزی چیزی را ادعا نکند که رخ نداده است.

### ۳. گام‌های ویزارد

`FacilityTypeCatalog`:

- `flow_supports_provisioning('medical_building')` → `true`
- `supports_multi_clinic_provisioning()` → `true`
- `flow_step_ids('medical_building')` → `['facility', 'building', 'practices', 'review', 'finish']`
- `flow_required_step_ids('medical_building')` → `['facility', 'building', 'practices', 'review']`
- `flow_steps('medical_building')` → `['نوع مرکز', 'ساختمان پزشکان و مدیر آن', 'مطب‌های مستقل و مدیر هر مطب', 'بازبینی آمادگی']`
- `plan_rules('medical_building')` **بدون تغییر**.

`CpmsSetupWizard::steps()` **بدون تغییر ماند**. دو گام تازه در `building_steps()` ثبت شده‌اند و فقط از راه `step_registry()` در `active_steps()` / `completed_step_ids()` / `mark_step_completed()` / `step_url()` / اعتبارسنجی `save()` ادغام می‌شوند؛ پس نصب‌های موجودِ «مطب» و «درمانگاه» دقیقاً همان رجیستری قبلی را دارند.

- **گام «ساختمان پزشکان»** — نام ساختمان پزشکان + انتخاب **صریح** مدیر آن از فهرست کاربران. عضویت مدیر ساختمان از مسیر موجود و مصوبِ `bootstrap_owner()` ساخته می‌شود: یک عضویت `organization_manager`، idempotent برای همان حساب، رد شونده برای حساب بیمار، رد شونده در صورت تعارض، و **بدون هیچ دسترسی بالینی، مالی یا پروندهٔ بیمار**. نقش وردپرس هیچ کاربری تغییر نمی‌کند.
- **گام «مطب‌ها»** — هر مطب با نام، تخصص و مدیر **صریح** خودش. هر مطب از `FacilitySetupService::add_clinic()` ساخته می‌شود (Clinic + Location اصلی، در وضعیت «نگه‌داشته»)، و مدیرش از مسیر موجودِ `designate_manager()` تعیین می‌شود؛ **این مسیر بازتر نشد**. گزینهٔ «این مطب متعلق به مدیر ساختمان پزشکان است» یک انتخاب **صریح برای همان یک مطب** است و هیچ مطب دیگری را تغییر نمی‌دهد. کلید درخواستِ یک‌بارمصرفِ سمت سرور تضمین می‌کند که بارگذاری دوباره یا دکمهٔ بازگشت مطب تکراری نسازد.

### ۴. تکمیل، فقط با دادهٔ واقعی

باز شدنِ گیت به‌تنهایی هیچ چیزی را ثابت نمی‌کند. `saveFinish()` برای جریان `medical_building` یک اجرای **واقعی** می‌خواهد (`building_run_is_genuinely_complete()`): نام ساختمان + مدیر صریحِ آن + دست‌کم یک مطبِ واقعی که هر کدام مدیر فعالِ صریحِ خودش را دارد — همه از پایگاه‌داده خوانده می‌شود. وگرنه تکمیل ثبت نمی‌شود و هیچ مطبی فعال نمی‌شود.

### ۵. آنچه تغییر **نکرد**

- صفحهٔ «مدیریت ساختمان پزشکان و درمانگاه‌ها» و اختیارش — بدون تغییر.
- `designate_clinic_manager()` به‌عنوان مسیر تعیین مدیر مطب — بازتر نشد؛ فقط پارامتر اختیاریِ انتهایی گرفت.
- کاتالوگ Capability — **هیچ تغییری نکرد**؛ هیچ جدول، migration یا ستون تازه‌ای افزوده نشد. «تخصص مطب» دادهٔ توصیفیِ همین اجراست که کنار رکورد اجرا ذخیره می‌شود و هرگز به‌عنوان اختیار خوانده نمی‌شود.
- جریان‌های «مطب» و «درمانگاه» و نصب‌های موجودشان — بدون تغییر (رجیستری گام‌ها، عنوان‌ها، تغییر مسیرِ نخستین ادعا و آزمون‌هایشان).
- `plan_rules()` و `flow_supports_inpatient()` — بدون تغییر.

---

## Consequences

**مثبت**

- مدیر وردپرس اکنون می‌تواند یک ساختمان پزشکان کامل را از همان ویزارد، با فارسیِ ساده و قابل فهم برای مبتدی، راه‌اندازی کند.
- هر مطب یک Clinic مستقل با مرز دادهٔ جداگانه است و تا فعال‌سازی صریح پذیرش نوبت ندارد.
- اختیار صریح، باریک، محدود به یک Organization و کاملاً ممیزی‌شده است.

**محدودیت‌ها و آگاهی‌ها**

- اختیارِ تازه عمداً به مدیر وردپرسی داده شده که عضویت فعال + مجوز پیکربندی همان مطب را دارد. این یک اختیارِ تازه است و باید در بازبینی‌های بعدی مجوزدهی دیده شود؛ اما هیچ دسترسی بالینی، مالی یا پروندهٔ بیماری ایجاد نمی‌کند و به ساختمان بیگانه نمی‌رسد.
- مدیر ساختمان پزشکان، اگر صریحاً مدیر مطبِ خودش هم شود، نقشِ موجودِ `cpms_manager` را در همان یک مطب می‌گیرد؛ این قابلیت‌ها قابلیت‌های موجود محصول‌اند و در این تصمیم تغییر نکرده‌اند.

---

## Impact Analysis

| حوزه | اثر |
|---|---|
| احراز هویت / مجوز | یک مسیر اختیار تازه، صریح و باریک؛ مسیر موجودِ «راه‌اندازی مرکز چنددرمانگاهی» بازتر **نشد** |
| داده / schema | هیچ جدول، ستون یا migration تازه‌ای افزوده نشد |
| کاتالوگ Capability | بدون تغییر |
| ممیزی | عملِ تازهٔ `ORGANIZATION_BUILDING_SETUP_RUN` + `authority` در meta؛ ردیف‌های مسیر بازاستفاده‌شده اکنون اختیارِ واقعاً به‌کاررفته را نام می‌برند |
| جریان‌های موجود (مطب / درمانگاه) | بدون تغییر — با آزمون و مرورگر تأیید شد |
| آزمون‌ها | ادعاهای گیت بسته به رفتار تازه به‌روزرسانی شدند (فهرست old → new در گزارش مأموریت)؛ هیچ متد آزمونی حذف نشد و ادعاهای امتناع حفظ و افزوده شدند |
