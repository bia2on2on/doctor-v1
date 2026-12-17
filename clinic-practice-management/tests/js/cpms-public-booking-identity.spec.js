'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '..', '..', 'assets', 'js', 'cpms-public-booking.js'), 'utf8');

assert.match(source, /تأیید هویت برای ادامهٔ رزرو/);
assert.match(source, /برای حفظ حریم خصوصی، پس از کد پیامکی یک بار هم کد ملی را وارد کنید/);
assert.match(source, /کد ملی با این شمارهٔ موبایل تأیید نشد/);
assert.match(source, /تعداد تلاش‌ها زیاد بود/);
assert.match(source, /config\.link_record_path/);
assert.match(source, /national_id: nationalId/);
assert.match(source, /CLINIC_PATIENT_PROOF_FAILED/);
assert.match(source, /public_clinic_ids/);
assert.match(source, /identityInput\.value = ''/);
assert.match(source, /registrationCompletedInSession/);
assert.doesNotMatch(source, /console\.(log|info|debug)\([^\n]*nationalId/);

const identitySubmit = source.match(/function submitIdentityStep\(\) \{([\s\S]*?)\n\t\t\}/);
assert.ok(identitySubmit, 'identity handler exists');
assert.match(source, /function digitsOnly\(value\)/);
assert.match(identitySubmit[1], /var nationalId = digitsOnly\(identityInput\.value\);/);
assert.doesNotMatch(identitySubmit[1], /otpDigits/);
console.log('PASS public booking identity-step source assertions');
