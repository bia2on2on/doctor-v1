# Offline license signing

`cd tools/license-signing` before any command below: `gen.php`/`gen.py` write
`license.key` next to the script in this folder, and `sign.php`/`sign.py` read
the `doc.json` path you give them relative to the folder you run them from.

Purpose: produce the Ed25519 signature for an offline license document that the
customer pastes on the CPMS System page (the «فعال‌سازی آفلاین/دستی» box). The
private key stays on the owner's offline computer; this folder is a bench for
that computer, not part of the plugin.

## Warning

`license.key` is a secret. Keep two copies on offline media in different places.
Do not email it, upload it, photograph it or commit it. Leak routes to avoid:
terminal screenshots, chat apps, cloud backup folders and notes apps. If it
leaks: make a new pair, rebuild the ZIP and re-sign the licences.

## Document shape for release 1

Release 1 uses the LEGACY shape: no `schema_version`, no `key_id`, no
`activation_id`, no `update_rights_until`. The v2 shape needs a ring entry in
`LicenseKeys.php` (`TRUSTED_PUBLIC_KEYS_B64`) and belongs to a later key rotation.

## Steps

1. Copy `LicenseKeys.php` somewhere safe.
2. Run `php gen.php` or `python3 gen.py`. It prints the 44-character PUBLIC key
   and writes `license.key` in this folder, `tools/license-signing/` (mode 0600,
   refuses to overwrite an existing file).
   Requirements: `php gen.php` needs the PHP sodium extension (package
   `php-sodium`, or `ext-sodium`). `python3 gen.py` needs `pip install pynacl`;
   on an Android phone terminal (Termux) run `pkg install python` first.
3. Put `license.key` on offline media.
4. Edit the constant `PRODUCTION_PUBLIC_B64` in
   `clinic-practice-management/src/Domain/Licensing/LicenseKeys.php` (line 23)
   so that it holds the 44 characters on ONE line.
5. Optional, for the update channel: the same edit for the constant
   `PRODUCTION_PUBLIC_B64` in `clinic-practice-management/src/Domain/Update/ReleaseKeys.php`
   (line 16), then
   `CPMS_RELEASE_STRICT=1 bin/build-release.sh` has to exit 0.
6. On the customer site open the System page and copy the full install id
   (32 hex characters).
7. Put it as `install_id` in `doc.json` and set `expires_at` as epoch SECONDS
   (example: 2027-01-01 00:00 UTC = 1798761600).
   `entitlements` (`features` and `limits`) is part of the signed document. A
   document without that section still activates and stores no entitlement at
   all, so every feature reads as off. Handwriting needs
   `features.handwriting` set to the JSON boolean `true`; a missing key,
   `false`, `"true"` or `1` locks new handwriting notes on the site.
8. Run `php sign.php doc.json` (or `python3 sign.py doc.json`): it prints one
   long line, a line with `---`, and an 88-character signature.
9. On the site paste the long line in the first box and the signature in the
   second box, then activate. If the second box is left empty the browser shows
   its own «Please fill out this field» bubble and no request is sent. A
   combined single blob pasted in the first box is refused by the server as
   malformed.
10. Expect the Persian success text with status `active`.

## Rules

- The document must not contain the `/` character in a value; the tools refuse
  it and `sign.php`/`sign.py` exit with code 3.
- The paste form has TWO fields (document line and signature). One combined blob
  is refused as malformed.

## Sample doc.json (legacy shape)

```json
{"product":"cpms","install_id":"<32 hex from the System page>","license_id":"CPMS-OWNER-0001","issued_at":1796083200,"expires_at":1798761600,"entitlements":{"features":{"api":true,"backup_remote":true,"handwriting":true,"multi_doctor":true,"ocr":true,"reports_advanced":true,"staff":true,"updates":true},"limits":{"branches":2,"doctors":5,"staff":10}}}
```

Features in `entitlements.features` are stored with the verified document.
`handwriting` is enforced from now on: it has to be the JSON boolean `true`.
The other seven flags are stored and not enforced yet.
