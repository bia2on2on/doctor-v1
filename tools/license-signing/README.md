# Offline license signing

Purpose: produce the Ed25519 signature for an offline license document that the
customer pastes on the CPMS System page (the «فعال‌سازی آفلاین/دستی» box). The
private key stays on the owner's offline computer; this folder is a bench for
that computer, not part of the plugin.

## Warning

`license.key` is a secret. Keep two copies on offline media in different places.
Do not email it, upload it, photograph it or commit it. If it leaks: make a new
pair, rebuild the ZIP and re-sign the licences.

## Document shape for release 1

Release 1 uses the LEGACY shape: no `schema_version`, no `key_id`, no
`activation_id`, no `update_rights_until`. The v2 shape needs a ring entry in
`LicenseKeys.php` (`TRUSTED_PUBLIC_KEYS_B64`) and belongs to a later key rotation.

## Steps

1. Copy `LicenseKeys.php` somewhere safe.
2. Run `php gen.php` (needs php-cli with sodium) or `python3 gen.py` (needs
   PyNaCl). It prints the 44-character PUBLIC key and writes `license.key`
   (mode 0600, refuses to overwrite an existing file).
3. Put `license.key` on offline media.
4. Edit `clinic-practice-management/src/Domain/Licensing/LicenseKeys.php` line 23
   so that `PRODUCTION_PUBLIC_B64` holds the 44 characters on ONE line.
5. Optional, for the update channel: the same edit for the update key in
   `clinic-practice-management/src/Domain/Update/ReleaseKeys.php` line 16, then
   `CPMS_RELEASE_STRICT=1 bin/build-release.sh` has to exit 0.
6. On the customer site open the System page and copy the full install id
   (32 hex characters).
7. Put it as `install_id` in `doc.json` and set `expires_at` as epoch SECONDS
   (example: 2027-01-01 00:00 UTC = 1798761600).
8. Run `php sign.php doc.json` (or `python3 sign.py doc.json`): it prints one
   long line, a line with `---`, and an 88-character signature.
9. On the site paste the long line in the first box and the signature in the
   second box, then activate.
10. Expect the Persian success text with status `active`.

## Rules

- The document must not contain the `/` character in a value; the tools refuse it.
- The paste form has TWO fields (document line and signature). One combined blob
  is refused as malformed.

## Sample doc.json (legacy shape)

```json
{"product":"cpms","install_id":"<32 hex from the System page>","license_id":"CPMS-OWNER-0001","issued_at":1796083200,"expires_at":1798761600,"entitlements":{"features":{"api":true,"backup_remote":true,"handwriting":true,"multi_doctor":true,"ocr":true,"reports_advanced":true,"staff":true,"updates":true},"limits":{"branches":2,"doctors":5,"staff":10}}}
```

Features in the document are stored but do not lock a gate in release 1.
