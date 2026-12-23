/*
 * The OpenPNE 3 inline compose behavior for the Classic timeline (_timelineAll's script,
 * server-rendered form): reveal the form, retire its no-JS fallback link, expand on focus,
 * count down from the form's limit, gate the submit, and proxy the offscreen file input through
 * the camera button. Every lookup is scoped to one form — the OpenPNE 3 ids repeat when two home
 * gadgets both render a compose box — and the reveal comes last, so a failure anywhere leaves
 * the hidden form and the working link, while a form that is never hidden drops its `timeline-nojs`
 * class instead.
 */
(function () {
  'use strict';

  var MAXLENGTH = 140;

  // Code points, over the body with its newlines normalized the way the server normalizes them
  // (StoreTimelinePostRequest) — so this counter, the server's max:140 and the mention offsets all
  // measure the same thing. String.length would count an astral emoji as two.
  function bodyLength(value) {
    return Array.from(value.replace(/\r\n?/g, '\n')).length;
  }

  function limits(form) {
    var max = parseInt(form.getAttribute('data-max-length') || '', 10);

    return {
      max: max > 0 ? max : MAXLENGTH,
      allowImageOnly: form.hasAttribute('data-allow-image-only')
    };
  }

  function canSubmit(body, hasFile, max, allowImageOnly) {
    if (bodyLength(body) > max) {
      return false;
    }

    return body !== '' || (allowImageOnly && hasFile);
  }

  // Refuses only what the server refuses whatever the file turns out to be (it sniffs the type): over
  // both caps, and neither typed as a picture nor typeless, which image-shrink-classic may yet shrink.
  function oversized(files, maxBytes) {
    return Array.prototype.some.call(files, function (file) {
      var type = String(file.type).toLowerCase();

      return file.size > maxBytes && type !== '' && type.indexOf('image/') !== 0;
    });
  }

  // `node --test` evaluates this file with a `module` in scope and takes the pure half alone —
  // here, so the inline reply layer's copy of this rule can be pinned against it.
  if (typeof module !== 'undefined') {
    module.exports = { bodyLength: bodyLength, limits: limits, canSubmit: canSubmit, oversized: oversized };

    return;
  }

  function setUp(form) {
    var textarea = form.querySelector('#timeline-textarea');
    var area = form.querySelector('#timeline-submit-area');
    var counter = form.querySelector('#counter');
    var submit = form.querySelector('#timeline-submit-button');
    var photoButton = form.querySelector('#timeline-upload-photo-button');
    var fileInput = form.querySelector('#timeline-submit-upload');
    var fileName = form.querySelector('#photo-file-name');
    var photoRemove = form.querySelector('#photo-remove');
    var postform = form.querySelector('.timeline-postform');
    if (!textarea || !area || !counter || !submit || !fileInput || !postform) {
      return false;
    }
    var rules = limits(form);
    var maxBytes = parseInt(form.getAttribute('data-upload-max-bytes') || '', 10);
    var tooLarge = form.getAttribute('data-upload-too-large') || '';

    function hasFile() {
      return !!(fileInput.files && fileInput.files.length > 0);
    }

    function sync() {
      var remaining = rules.max - bodyLength(textarea.value);
      counter.textContent = String(remaining);
      // OpenPNE 3 counter.js: red past the limit, orange for the last 25, black otherwise.
      counter.style.color = remaining < 0 ? '#FF0000' : (remaining <= 25 ? '#FFA500' : '#000000');
      submit.disabled = !canSubmit(textarea.value, hasFile(), rules.max, rules.allowImageOnly);
    }

    function expand() {
      postform.style.paddingBottom = '30px';
      textarea.rows = 3;
      area.style.display = 'inline';
    }

    function showFiles() {
      var names = Array.prototype.map.call(fileInput.files || [], function (file) {
        return file.name;
      });
      if (fileName) {
        fileName.textContent = (names.length > 1 ? '(' + names.length + ') ' : '') + names.join(', ');
        fileName.title = names.join(', ');
      }
      if (photoRemove) {
        photoRemove.style.display = names.length > 0 ? 'inline' : 'none';
      }
    }

    textarea.addEventListener('input', sync);
    if (photoButton) {
      photoButton.addEventListener('click', function () {
        fileInput.click();
      });
    }
    fileInput.addEventListener('change', function () {
      var uploadError = form.querySelector('#timeline-upload-error');
      if (maxBytes > 0 && oversized(fileInput.files || [], maxBytes)) {
        fileInput.value = '';
        if (!uploadError) {
          uploadError = document.createElement('div');
          uploadError.id = 'timeline-upload-error';
          area.parentNode.insertBefore(uploadError, area);
        }
        uploadError.setAttribute('role', 'alert');
        uploadError.textContent = tooLarge;
        uploadError.style.display = 'block';
      } else if (uploadError) {
        uploadError.style.display = 'none';
      }
      showFiles();
      sync();
    });
    if (photoRemove) {
      photoRemove.addEventListener('click', function () {
        fileInput.value = '';
        showFiles();
        sync();
      });
    }

    // A failed POST reloads with the draft in place: keep the box open on what the member wrote.
    function takeDraft() {
      showFiles();
      sync();
      if (textarea.value !== '' || hasFile()) {
        expand();
      }
    }

    takeDraft();
    // Going back, a browser that kept no copy of the page puts the draft in after this script has run, with no `input`.
    window.addEventListener('pageshow', takeDraft);
    // `pageshow` waits for every picture of the page; the member may not.
    textarea.addEventListener('focus', function () {
      takeDraft();
      expand();
    });
    form.hidden = false;
    form.classList.remove('timeline-nojs');
    return true;
  }

  var forms = document.querySelectorAll('[data-timeline-compose]');
  var allReady = forms.length > 0;
  var i;
  for (i = 0; i < forms.length; i += 1) {
    if (!setUp(forms[i])) {
      allReady = false;
    }
  }
  // The links retire only once every box on the page took over; a box that failed to wire keeps
  // its no-JS path alive.
  if (allReady) {
    var fallbacks = document.querySelectorAll('[data-timeline-compose-fallback]');
    for (i = 0; i < fallbacks.length; i += 1) {
      fallbacks[i].hidden = true;
    }
  }
})();
