jQuery(document).ready(function ($) {
  function showFeedback(message, success = false) {
    const $fb = $('#rc-two-leg-feedback');
    $fb.text(message);
    $fb.css('color', success ? '#060' : '#b00'); // green for success, red for error
  }

  function openModal() {
    const $modal = $('#rc-two-leg-modal');
    $modal.removeAttr('hidden').show();
    showFeedback('');
    setTimeout(() => {
      $('#rc-two-leg-phone').trigger('focus');
    }, 0);
    trapFocus($modal[0]);
  }

  function closeModal() {
    const $modal = $('#rc-two-leg-modal');
    $modal.hide().attr('hidden', 'hidden');
    showFeedback('');
    releaseFocusTrap();
  }

  // Support multiple trigger IDs for backwards compatibility
  $('#rc-two-leg-modal-trigger, #cluett-open-modal').on('click', function (e) {
    e.preventDefault();
    openModal();
  });

  $('#rc-two-leg-no').on('click', function () {
    closeModal();
  });

  $('#rc-two-leg-yes').on('click', function () {
    const phone = $('#rc-two-leg-phone').val();
    const regex = /^\(\d{3}\) \d{3}-\d{4}$/;

    if (!regex.test(phone)) {
      showFeedback('Please enter a valid phone number in the format (902) 999-9999.');
      return;
    }

    const endpoint = (window.RC2LegCall && RC2LegCall.restUrl ? RC2LegCall.restUrl.replace(/\/$/, '') : '/wp-json/rc-two-leg/v1') + '/connect';
    $.ajax({
      url: endpoint,
      method: 'POST',
      contentType: 'application/json',
      headers: { 'X-WP-Nonce': (window.RC2LegCall && RC2LegCall.nonce) ? RC2LegCall.nonce : '' },
      data: JSON.stringify({ phone }),
      success: function (res) {
        if (res.ok) {
          const msg = (window.RC2LegCall && RC2LegCall.sandbox) ? '✅ Sandbox mode: no call placed. Normalized: ' + (res.normalizedPhone || '') : "✅ Thank you. Please standby — you'll receive a call momentarily.";
          showFeedback(msg, true);
          setTimeout(() => {
            closeModal();
          }, 4000);
        } else {
          showFeedback("⚠️ Something went wrong: " + (res.error || "Unknown error"));
        }
      },
      error: function (xhr) {
        let msg = '⚠️ Server error';
        try {
          const j = JSON.parse(xhr.responseText);
          if (j && j.message) msg += ': ' + j.message;
        } catch (e) {
          if (xhr.responseText) msg += ': ' + xhr.responseText;
        }
        showFeedback(msg);
      }
    });
  });

  $('#rc-two-leg-phone').on('input', function () {
    let val = $(this).val().replace(/\D/g, '');
    if (val.length > 10) val = val.slice(0, 10);
    if (val.length > 6) {
      val = `(${val.slice(0,3)}) ${val.slice(3,6)}-${val.slice(6)}`;
    } else if (val.length > 3) {
      val = `(${val.slice(0,3)}) ${val.slice(3)}`;
    } else if (val.length > 0) {
      val = `(${val}`;
    }
    $(this).val(val);
  });

  // Accessibility: Esc to close
  $(document).on('keydown', function (e) {
    if (e.key === 'Escape') {
      const $modal = $('#rc-two-leg-modal');
      if ($modal.is(':visible')) {
        closeModal();
      }
    }
  });

  // Focus trap
  let previousFocus = null;
  function trapFocus(modalEl) {
    previousFocus = document.activeElement;
    const focusable = modalEl.querySelectorAll('a[href], button, input, textarea, select, [tabindex]:not([tabindex="-1"])');
    const first = focusable[0];
    const last = focusable[focusable.length - 1];
    if (first) first.focus();
    modalEl.addEventListener('keydown', handleTrap);
    function handleTrap(event) {
      if (event.key !== 'Tab') return;
      if (event.shiftKey) {
        if (document.activeElement === first) {
          event.preventDefault();
          last.focus();
        }
      } else {
        if (document.activeElement === last) {
          event.preventDefault();
          first.focus();
        }
      }
    }
    modalEl._trapHandler = handleTrap;
  }
  function releaseFocusTrap() {
    const modalEl = document.getElementById('rc-two-leg-modal');
    if (modalEl && modalEl._trapHandler) {
      modalEl.removeEventListener('keydown', modalEl._trapHandler);
      delete modalEl._trapHandler;
    }
    if (previousFocus && typeof previousFocus.focus === 'function') {
      previousFocus.focus();
    }
  }
});
