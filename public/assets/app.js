/* JavaScript is on: the few no-JS fallbacks hide themselves. See .nojs-only in app.css. */
document.documentElement.className += ' js';

/*
 * Animal form: the breed list follows the chosen species.
 *
 * Plain JavaScript, no library, no build step. It is a convenience only: the server
 * refuses a breed that does not belong to the selected species (ClientsController::animalErrors),
 * so the form still works with JavaScript turned off.
 *
 * Data comes from the select's data-breeds attribute (JSON, escaped by the template):
 * [{"id": 4, "species_id": 1, "name_ar": "..."}, ...]
 */
(function () {
  'use strict';

  var species = document.getElementById('species_id');
  var breed = document.getElementById('breed_id');
  var hint = document.getElementById('breed-hint');
  if (!species || !breed) {
    return;
  }

  var raw = breed.getAttribute('data-breeds');
  if (!raw) {
    return;
  }
  var breeds;
  try {
    breeds = JSON.parse(raw);
  } catch (err) {
    return; // leave the server-rendered list alone
  }
  if (!Array.isArray(breeds)) {
    return;
  }

  var blank = breed.options.length > 0 ? breed.options[0].cloneNode(true) : null;

  function render() {
    var speciesId = species.value;
    var wanted = breed.value;
    var list = [];
    for (var i = 0; i < breeds.length; i++) {
      if (speciesId !== '' && String(breeds[i].species_id) === speciesId) {
        list.push(breeds[i]);
      }
    }

    while (breed.options.length > 0) {
      breed.remove(0);
    }
    if (blank) {
      breed.appendChild(blank.cloneNode(true));
    }
    for (var j = 0; j < list.length; j++) {
      var option = document.createElement('option');
      option.value = String(list[j].id);
      option.textContent = list[j].name_ar;
      if (String(list[j].id) === wanted) {
        option.selected = true;
      }
      breed.appendChild(option);
    }

    breed.disabled = speciesId === '' || list.length === 0;
    if (hint) {
      if (speciesId === '') {
        hint.textContent = 'اختار النوع الأول، وقائمة السلالة هتتقلّم عليه لوحده.';
      } else if (list.length === 0) {
        hint.textContent = 'مفيش سلالات مسجّلة للنوع ده — اكتبها في الخانة اللي جنبه.';
      } else {
        hint.textContent = 'القائمة مقصورة على سلالات النوع المختار.';
      }
    }
  }

  species.addEventListener('change', function () {
    // A breed from the old species must not survive the change.
    breed.value = '';
    render();
  });

  render();
})();

/*
 * Booking form: find the client while typing, then fill the animal list from that client.
 *
 * Plain JavaScript, no library, no build step, and a convenience only. With JavaScript off the same
 * form is a GET search that reloads the page with the matching clients, and each match is a link that
 * reloads it with that client chosen (templates/appointments/form.php). Nothing here decides anything:
 * the server still refuses an animal that does not belong to the client, and still refuses a clash.
 *
 * The list is built with textContent, never innerHTML: a client's name is data, not markup.
 */
(function () {
  'use strict';

  var form = document.getElementById('client-lookup');
  var input = document.getElementById('q');
  var list = document.getElementById('q-suggest');
  var statics = document.getElementById('client-results');
  var booking = document.getElementById('booking');
  var bookingForm = document.getElementById('booking-form');
  var ownerId = document.getElementById('owner-id');
  var ownerName = document.getElementById('owner-name');
  var ownerPhone = document.getElementById('owner-phone');
  var picked = document.getElementById('owner-picked');
  var needed = document.getElementById('owner-needed');
  var animal = document.getElementById('animal');
  var hint = document.getElementById('animal-hint');

  if (!form || !input || !list || !booking || !bookingForm || !ownerId || !animal) {
    return;
  }

  var searchUrl = form.getAttribute('data-url') || '';
  var animalsUrl = bookingForm.getAttribute('data-animals-url') || '';
  var MIN = 2;
  var timer = null;
  var inflight = null;
  var items = [];
  var active = -1;

  function clear(node) {
    while (node.firstChild) {
      node.removeChild(node.firstChild);
    }
  }

  function close() {
    list.hidden = true;
    list.innerHTML = '';
    items = [];
    active = -1;
    input.setAttribute('aria-expanded', 'false');
    if (statics) {
      statics.hidden = false;
    }
  }

  function open() {
    list.hidden = false;
    input.setAttribute('aria-expanded', 'true');
    // The server-rendered results stay in the page; the overlay covers them while typing.
    if (statics) {
      statics.hidden = true;
    }
  }

  function highlight(next) {
    if (items.length === 0) {
      return;
    }
    active = (next + items.length) % items.length;
    for (var i = 0; i < items.length; i++) {
      items[i].className = i === active ? 'on' : '';
    }
  }

  function render(clients) {
    clear(list);
    items = [];
    active = -1;
    if (!clients || clients.length === 0) {
      var none = document.createElement('li');
      none.className = 'none';
      none.textContent = 'مفيش عميل بالاسم أو الرقم ده.';
      list.appendChild(none);
      open();
      return;
    }
    clients.forEach(function (c) {
      var li = document.createElement('li');
      li.setAttribute('role', 'option');

      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'sug';

      var name = document.createElement('span');
      name.className = 'sug-name';
      name.textContent = c.full_name;
      btn.appendChild(name);

      var phone = document.createElement('span');
      phone.className = 'l';
      phone.textContent = c.phone_mobile;
      btn.appendChild(phone);

      if (c.animal_count > 0) {
        var n = document.createElement('span');
        n.className = 'muted';
        n.textContent = c.animal_count + ' حيوان';
        btn.appendChild(n);
      }
      if (c.status === 'inactive') {
        var off = document.createElement('span');
        off.className = 'tag off';
        off.textContent = 'غير نشط';
        btn.appendChild(off);
      }

      btn.addEventListener('click', function () {
        pick(c);
      });

      li.appendChild(btn);
      list.appendChild(li);
      items.push(li);
    });
    open();
  }

  function fillAnimals(animals) {
    clear(animal);
    var blank = document.createElement('option');
    blank.value = '';
    blank.textContent = 'بدون حيوان محدد';
    animal.appendChild(blank);

    (animals || []).forEach(function (a) {
      var o = document.createElement('option');
      o.value = String(a.id);
      o.textContent = a.name + ' · ' + a.species;
      animal.appendChild(o);
    });

    animal.disabled = false;
    if (hint) {
      hint.textContent = (animals && animals.length > 0)
        ? 'الحيوانات اللي تحت العميل ده بس.'
        : 'العميل ده مفيهوش حيوانات مسجلة.';
    }
  }

  function loadAnimals(id) {
    if (animalsUrl === '') {
      return;
    }
    animal.disabled = true;
    if (hint) {
      hint.textContent = 'بنجيب حيوانات العميل…';
    }
    fetch(animalsUrl + '?owner_id=' + encodeURIComponent(id), {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' }
    }).then(function (r) {
      if (!r.ok) {
        throw new Error('lookup failed');
      }
      return r.json();
    }).then(function (data) {
      fillAnimals(data && data.animals ? data.animals : []);
    }).catch(function () {
      animal.disabled = false;
      if (hint) {
        hint.textContent = 'تعذر تحميل حيوانات العميل. اضغط «تحديث القائمة» أو أعد تحميل الصفحة.';
      }
    });
  }

  function pick(c) {
    ownerId.value = String(c.id);
    if (ownerName) {
      ownerName.textContent = c.full_name;
    }
    if (ownerPhone) {
      ownerPhone.textContent = c.phone_mobile;
    }
    if (picked) {
      picked.hidden = false;
    }
    if (needed) {
      needed.hidden = true;
    }
    booking.hidden = false;
    input.value = c.full_name;
    close();
    loadAnimals(c.id);
  }

  /** The client was changed after being picked: forget the pick so a mismatched pair cannot be submitted. */
  function unpick() {
    if (ownerId.value === '') {
      return;
    }
    ownerId.value = '';
    if (picked) {
      picked.hidden = true;
    }
    if (needed) {
      needed.hidden = false;
    }
    booking.hidden = true;
    clear(animal);
    var blank = document.createElement('option');
    blank.value = '';
    blank.textContent = 'بدون حيوان محدد';
    animal.appendChild(blank);
    animal.disabled = true;
    if (hint) {
      hint.textContent = 'قائمة الحيوانات بتتحدد بعد اختيار العميل.';
    }
  }

  function search(q) {
    if (inflight && typeof inflight.abort === 'function') {
      inflight.abort();
    }
    var ctrl = typeof AbortController === 'function' ? new AbortController() : null;
    inflight = ctrl;
    var opts = { credentials: 'same-origin', headers: { Accept: 'application/json' } };
    if (ctrl) {
      opts.signal = ctrl.signal;
    }
    fetch(searchUrl + '?q=' + encodeURIComponent(q), opts)
      .then(function (r) {
        if (!r.ok) {
          throw new Error('lookup failed');
        }
        return r.json();
      })
      .then(function (data) {
        render(data && data.clients ? data.clients : []);
      })
      .catch(function (err) {
        if (err && err.name === 'AbortError') {
          return;
        }
        close(); // the GET search still works, so fall back to it quietly
      });
  }

  input.addEventListener('input', function () {
    unpick();
    var q = input.value.trim();
    if (timer) {
      clearTimeout(timer);
      timer = null;
    }
    if (q.length < MIN) {
      close();
      return;
    }
    timer = setTimeout(function () {
      search(q);
    }, 180);
  });

  input.addEventListener('keydown', function (ev) {
    if (list.hidden) {
      return;
    }
    if (ev.key === 'ArrowDown') {
      ev.preventDefault();
      highlight(active + 1);
    } else if (ev.key === 'ArrowUp') {
      ev.preventDefault();
      highlight(active - 1);
    } else if (ev.key === 'Enter' && active >= 0 && items[active]) {
      ev.preventDefault();
      var btn = items[active].querySelector('button');
      if (btn) {
        btn.click();
      }
    } else if (ev.key === 'Escape') {
      close();
    }
  });

  document.addEventListener('click', function (ev) {
    if (!list.hidden && !form.contains(ev.target)) {
      close();
    }
  });
})();

/*
 * Phone layout: the sidebar becomes a drawer behind the menu button.
 *
 * Plain JavaScript, no library, no build step. Without it the CSS still gives a usable page: below
 * 900px the nav is a horizontal strip above the content (see app.css), so every link stays reachable.
 * Nothing here decides anything; it only shows and hides the nav.
 */
(function () {
  'use strict';

  var btn = document.getElementById('navbtn');
  var side = document.getElementById('side');
  var scrim = document.getElementById('navscrim');
  if (!btn || !side || !scrim) {
    return;
  }

  function open() {
    document.body.classList.add('nav-open');
    scrim.hidden = false;
    btn.setAttribute('aria-expanded', 'true');
    var first = side.querySelector('a');
    if (first) {
      first.focus();
    }
  }

  function close() {
    if (!document.body.classList.contains('nav-open')) {
      return;
    }
    document.body.classList.remove('nav-open');
    scrim.hidden = true;
    btn.setAttribute('aria-expanded', 'false');
  }

  btn.addEventListener('click', function () {
    if (document.body.classList.contains('nav-open')) {
      close();
      btn.focus();
    } else {
      open();
    }
  });

  scrim.addEventListener('click', function () {
    close();
    btn.focus();
  });

  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape' && document.body.classList.contains('nav-open')) {
      close();
      btn.focus();
    }
  });

  // A link inside the drawer navigates away; closing first avoids a flash of the open drawer.
  side.addEventListener('click', function (ev) {
    var a = ev.target.closest ? ev.target.closest('a') : null;
    if (a) {
      close();
    }
  });

  // Widening past the drawer breakpoint must not leave the page in the drawer state.
  var wide = window.matchMedia('(min-width: 901px)');
  var onChange = function (mq) {
    if (mq.matches) {
      close();
    }
  };
  if (wide.addEventListener) {
    wide.addEventListener('change', onChange);
  } else if (wide.addListener) {
    wide.addListener(onChange);
  }
})();

/*
 * Bell: opening it marks the current notifications as read.
 *
 * The form inside the dropdown does the same thing without JavaScript; this only saves the click.
 * The keys are never sent from here: the server recomputes them, so nothing can be forged.
 */
(function () {
  'use strict';

  var bell = document.getElementById('bell');
  var form = document.getElementById('bell-read');
  var badge = document.getElementById('bellcount');
  if (!bell || !form || !badge || badge.hidden) {
    return;
  }

  var sent = false;
  bell.addEventListener('toggle', function () {
    if (!bell.open || sent) {
      return;
    }
    sent = true;
    window.setTimeout(function () {
      fetch(form.action, {
        method: 'POST',
        body: new FormData(form),
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'fetch' }
      }).then(function (r) {
        if (r.ok || r.redirected) {
          badge.hidden = true;
        } else {
          sent = false;
        }
      }).catch(function () {
        sent = false;
      });
    }, 900);
  });

  // تاريخ المتابعة: بنعرض التاريخ بالعربي تحت الحقل عشان الطبيب يتأكد قبل الإنهاء.
  var fu = document.querySelector('#follow_up_on');
  var fuOut = document.querySelector('[data-followup-ar]');
  if (fu && fuOut) {
    var showFollowUp = function () {
      if (!fu.value) { fuOut.hidden = true; fuOut.textContent = ''; return; }
      var d = new Date(fu.value + 'T00:00:00');
      if (isNaN(d.getTime())) { fuOut.hidden = true; return; }
      try {
        fuOut.textContent = 'يعني: ' + new Intl.DateTimeFormat('ar-EG-u-nu-latn', { weekday: 'long', day: 'numeric', month: 'long' }).format(d);
      } catch (e) { fuOut.textContent = fu.value; }
      fuOut.hidden = false;
    };
    fu.addEventListener('change', showFollowUp);
    fu.addEventListener('input', showFollowUp);
    showFollowUp();
  }
})();
