/* زر الطباعة في الروشتة. الملف خارجي عشان الـ CSP بيمنع السكربت المضمّن. */
(function () {
  'use strict';
  var b = document.querySelector('[data-rx]');
  if (!b) { return; }
  b.addEventListener('click', function () { window.print(); });
})();
