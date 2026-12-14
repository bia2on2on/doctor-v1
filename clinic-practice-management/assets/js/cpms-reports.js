(function () {
    'use strict';
    var button = document.querySelector('.cpms-reports-print');
    if (button) {
        button.addEventListener('click', function () { window.print(); });
    }
}());
