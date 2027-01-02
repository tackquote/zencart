/**
 * TackQuote for Zen Cart — storefront "Request a Quote" button behavior.
 * No dependency on jQuery; posts form-encoded data to ajax_tack_quote_request.php.
 */
(function () {
  'use strict';

  document.addEventListener('DOMContentLoaded', function () {
    var openBtn = document.getElementById('tackQuoteOpenBtn');
    var modal = document.getElementById('tackQuoteModal');
    var closeBtn = document.getElementById('tackQuoteClose');
    var submitBtn = document.getElementById('tackQuoteSubmit');
    var errorEl = document.getElementById('tackQuoteError');
    var successEl = document.getElementById('tackQuoteSuccess');

    if (!openBtn || !modal) {
      return;
    }

    // What the form is about: this product and its quantity box, or the combinations the
    // size and color grid (tack_option_grid.js) added.
    var gridLines = [];
    var removeLabel = '';
    var aboutGrid = false;
    var linesEl = document.getElementById('tackQuoteLines');
    var quantityEl = document.getElementById('tackQuoteQuantity');
    var ownQuantity = false;
    if (quantityEl) {
      quantityEl.addEventListener('input', function () {
        ownQuantity = true;
      });
    }

    /** One message at a time: the one before it leaves the page, not only the eye. */
    function say(el, text) {
      [errorEl, successEl].forEach(function (one) {
        if (!one) return;
        one.textContent = one === el ? text : '';
        one.style.display = one === el ? 'block' : 'none';
      });
    }

    function showForm(withGrid) {
      aboutGrid = withGrid && gridLines.length > 0;
      if (quantityEl && quantityEl.parentElement) {
        quantityEl.parentElement.style.display = aboutGrid ? 'none' : '';
      }
      // As many as the shopper set beside "Add to Cart", until they change it in this form.
      // Zen Cart's product form has the name cart_quantity too.
      if (quantityEl && !ownQuantity) {
        var box = document.querySelectorAll('input[name="cart_quantity"]')[0];
        var wanted = box ? parseInt(box.value, 10) : 0;
        if (wanted > 0) quantityEl.value = String(wanted);
      }
      if (linesEl) {
        linesEl.style.display = aboutGrid ? '' : 'none';
        linesEl.textContent = '';
        gridLines.forEach(function (line) {
          var item = document.createElement('li');
          var name = document.createElement('span');
          name.textContent = line.quantity + ' \u00d7 ' + line.name;
          var remove = document.createElement('button');
          remove.type = 'button';
          remove.textContent = removeLabel;
          remove.setAttribute('aria-label', removeLabel + ' ' + line.name);
          remove.addEventListener('click', function () {
            gridLines.splice(gridLines.indexOf(line), 1);
            if (gridLines.length) showForm(true);
            else modal.style.display = 'none';
          });
          item.appendChild(name);
          item.appendChild(remove);
          linesEl.appendChild(item);
        });
      }
      if (submitBtn) submitBtn.disabled = false;
      say(null);
      modal.style.display = 'flex';
    }

    // Without the list in the template the shopper could not see what is asked, so a
    // template that holds an older copy of tpl_tack_quote_button.php gets no grid.
    if (linesEl) {
      window.TackQuoteForm = {
        /** Lines `{id, name, quantity}`; the same combination again adds up. */
        add: function (lines, remove) {
          removeLabel = remove;
          lines.forEach(function (line) {
            var same = gridLines.filter(function (kept) {
              return kept.id === line.id;
            })[0];
            if (same) same.quantity += line.quantity;
            else gridLines.push({ id: line.id, name: line.name, quantity: line.quantity });
          });
        },
        open: function () {
          showForm(true);
        },
      };
    }

    openBtn.addEventListener('click', function () {
      showForm(false);
    });

    if (closeBtn) {
      closeBtn.addEventListener('click', function () {
        modal.style.display = 'none';
      });
    }

    if (submitBtn) {
      submitBtn.addEventListener('click', function () {
        var email = document.getElementById('tackQuoteEmail').value;
        var quantity = document.getElementById('tackQuoteQuantity').value;
        var note = document.getElementById('tackQuoteNote').value;
        var ajaxUrl = openBtn.getAttribute('data-ajax-url');
        var productId = openBtn.getAttribute('data-product-id');

        say(null);
        submitBtn.disabled = true;

        var body = new URLSearchParams();
        body.set('email', email);
        body.set('note', note);
        body.set('quantity', quantity);
        body.set('products_id', productId);
        var sentLines = aboutGrid;
        if (sentLines) {
          body.set(
            'lines',
            JSON.stringify(
              gridLines.map(function (line) {
                return { id: line.id, quantity: line.quantity };
              })
            )
          );
        } else {
          // The options chosen in the store's own product form: id[3], id[3][21], id[txt_4].
          Array.prototype.forEach.call(document.querySelectorAll('[name^="id["]'), function (option) {
            if (option.disabled || ((option.type === 'radio' || option.type === 'checkbox') && !option.checked)) return;
            // A file is not sent, only its name.
            body.set(option.name, option.type === 'file' ? (option.files[0] ? option.files[0].name : '') : option.value);
          });
        }
        // Lane n10 G3: the seller's own questions, if the form shows any. The server reads
        // only the keys the seller's policy names.
        var regFields = document.querySelectorAll('#tackQuoteRegistration input, #tackQuoteRegistration select, #tackQuoteRegistration textarea');
        for (var i = 0; i < regFields.length; i++) {
          var field = regFields[i];
          if (!field.name) {
            continue;
          }
          body.set(field.name, field.type === 'checkbox' ? (field.checked ? '1' : '') : field.value.trim());
        }

        fetch(ajaxUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: body.toString(),
        })
          .then(function (res) {
            return res.json().then(function (data) {
              return { ok: res.ok, data: data };
            });
          })
          .then(function (result) {
            submitBtn.disabled = false;
            if (!result.ok || !result.data.success) {
              say(
                errorEl,
                (result.data && result.data.message) ||
                  'Could not create the quote. Please try again.'
              );
              return;
            }
            if (sentLines) {
              // Sent once: another press must not ask for the same lines again.
              gridLines = [];
              submitBtn.disabled = true;
            }
            say(successEl, 'Quote request sent. Check your email for a link to the quote.');
          })
          .catch(function () {
            submitBtn.disabled = false;
            say(errorEl, 'Could not reach TackQuote. Please try again.');
          });
      });
    }
  });
})();
