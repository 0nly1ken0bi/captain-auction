(function () {
  'use strict';
  var form = document.getElementById('create-form');
  var button = document.getElementById('create-btn');

  form.addEventListener('submit', function (event) {
    event.preventDefault();
    var title = document.getElementById('title').value.trim();
    if (!title) return;
    CA.busy(button, CA.api('create', { body: { title: title } }).then(function (data) {
      CA.remember({ id: data.id, key: data.key, role: 'organiser', title: title });
      location.href = CA.link('setup.php', data.id, data.key);
    })).catch(function (error) { CA.toast(error.message, 'bad'); });
  });
})();
