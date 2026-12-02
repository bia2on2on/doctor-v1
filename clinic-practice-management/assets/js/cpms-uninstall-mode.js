/**
 * UNINSTALL-TWO-MODES — پنجرهٔ انتخاب حالت در فهرست افزونه‌ها (plugins.php).
 *
 * Progressive enhancement: بدون این فایل، حذف همین‌طور که وردپرس انجام می‌دهد
 * ادامه می‌یابد و حالت از تنظیمِ ماندگار خوانده می‌شود (D1). این فایل فقط یک
 * انتخابِ موقت (armed، ۱۵ دقیقه) را پیش از ادامهٔ حذف ثبت می‌کند.
 *
 * فقط ردیفِ همین افزونه رهگیری می‌شود (data-plugin یا مقدارِ checked[]).
 * انصراف در پنجره = توقف حذف؛ کادر خالی + تأیید = «حذف موقت»؛ عبارت دقیقِ
 * «حذف کامل» در کادر = «حذف کامل». مجوز واقعی سمتِ سرور بررسی می‌شود
 * (nonce + cpms_config + delete_plugins + تطبیق عبارت).
 */
(function () {
    'use strict';

    var data = window.CpmsUninstallModeData;
    if (!data || !data.ajaxUrl || !data.plugin_file) {
        return;
    }

    var busy = false;

    function quote() {
        return String(data.fullWord || '');
    }

    function message() {
        return 'پیش از حذف افزونه، حالت حذف را تعیین کنید.\n\n' +
            '• «حذف موقت» (پیش‌فرض): فقط اقلام موقت (Transient، WP-Cron) پاک می‌شود و داده‌ها می‌مانند.\n' +
            '• «حذف کامل»: پرونده‌های بیماران، بکاپ‌ها، جدول‌ها و تنظیمات هم پاک می‌شوند.\n\n' +
            'برای «حذف کامل» عبارت «' + quote() + '» را تایپ کنید؛ برای «حذف موقت» کادر را خالی بگذارید.';
    }

    function askMode() {
        if (window.CpmsDialog && typeof window.CpmsDialog.prompt === 'function') {
            return window.CpmsDialog.prompt(message(), {
                title: 'حالت حذف افزونه',
                confirmLabel: 'ادامهٔ حذف',
                cancelLabel: 'انصراف'
            });
        }

        return Promise.resolve(window.prompt(message(), ''));
    }

    function post(mode, word) {
        var body = new URLSearchParams();
        body.set('action', data.action);
        body.set('nonce', data.nonce);
        body.set('mode', mode);
        body.set('confirm_word', word);

        return fetch(data.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString()
        });
    }

    function proceed(navigate) {
        try {
            navigate();
        } catch (e) {
            window.location.reload();
        }
    }

    function decideThen(navigate) {
        if (busy) {
            return;
        }
        busy = true;

        askMode().then(function (typed) {
            if (typed === null || typeof typed === 'undefined') {
                busy = false;
                return;
            }

            var word = String(typed).trim();
            var mode = word === quote() ? 'full' : 'keep';

            post(mode, word).then(function () {
                proceed(navigate);
            }).catch(function () {
                // D1 fallback: ثبتِ انتخاب ممکن نشد؛ حذف با تنظیمِ ماندگار ادامه می‌یابد.
                proceed(navigate);
            });
        }).catch(function () {
            busy = false;
        });
    }

    function isOurRow(row) {
        if (!row) {
            return false;
        }
        var plugin = row.getAttribute('data-plugin');
        return !!plugin && plugin === data.plugin_file;
    }

    function rowOf(link) {
        var node = link;
        while (node && node !== document) {
            if (node.tagName === 'TR') {
                return node;
            }
            node = node.parentNode;
        }
        return null;
    }

    document.addEventListener('click', function (event) {
        var link = event.target && event.target.closest ? event.target.closest('a') : null;
        if (!link || !link.href || link.href.indexOf('action=delete') === -1) {
            return;
        }

        var row = rowOf(link);
        if (!isOurRow(row)) {
            return;
        }

        var href = link.href;
        event.preventDefault();
        decideThen(function () {
            window.location.assign(href);
        });
    }, true);

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form || form.tagName !== 'FORM') {
            return;
        }

        var action = form.querySelector('select[name="action"]');
        var action2 = form.querySelector('select[name="action2"]');
        var chosen = action && action.value ? action.value : (action2 ? action2.value : '');
        if (chosen !== 'delete-selected') {
            return;
        }

        var boxes = form.querySelectorAll('input[name="checked[]"]:checked');
        var ours = false;
        for (var i = 0; i < boxes.length; i += 1) {
            if (boxes[i].value === data.plugin_file) {
                ours = true;
                break;
            }
        }
        if (!ours) {
            return;
        }

        event.preventDefault();
        decideThen(function () {
            form.submit();
        });
    }, false);
})();
