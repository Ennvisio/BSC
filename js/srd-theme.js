/* =========================================================================
   SRD Admin — srd-theme.js
   Requires jQuery (already loaded on the existing pages).
   Handles: mobile off-canvas sidebar toggle + backdrop close.
   Active-nav-item is set server-side in partials/sidebar.blade.php
   (Route::current()->uri()), so the client-side detection from the
   original theme.js isn't needed here.
   ========================================================================= */
$(function () {
  var $body = $('body');

  function openSidebar() {
    $body.addClass('srd-sidebar-open');
  }
  function closeSidebar() {
    $body.removeClass('srd-sidebar-open');
  }

  $(document).on('click', '.js-srd-menu-toggle', function (e) {
    e.preventDefault();
    $body.hasClass('srd-sidebar-open') ? closeSidebar() : openSidebar();
  });

  $(document).on('click', '.srd-sidebar-backdrop, .js-srd-sidebar-close', function () {
    closeSidebar();
  });

  // close the drawer automatically if the viewport is resized back to desktop
  $(window).on('resize', function () {
    if ($(window).width() >= 992) closeSidebar();
  });

  // Phone card view: label the rows that are already on the page. Rows that
  // DataTables draws later (paging, search, ajax) are caught by the draw.dt
  // handler below.
  $('table.srd-cards').each(function () { srdCardLabels(this); });

  // Long text in a frozen column (.srd-clamp) is cut to 3 lines on phones;
  // a tap shows the rest. Clicks on a link or button inside still work.
  $(document).on('click', '.srd-clamp', function (e) {
    if ($(e.target).closest('a, button').length) return;
    $(this).toggleClass('is-open');
  });
});

/* -------------------------------------------------------------------------
   Phone card view for list tables - see "list tables become cards" in
   css/srd-theme.css. Copies each column header's text into its cells as
   data-label (printed by the card CSS), and turns a header's data-card
   (title | hide | actions; th.action means actions) into a class on its
   cells. Uses the LAST header row, which is the one cells line up with,
   and counts colspans so a grouping row or a wide cell doesn't shift them.
   ------------------------------------------------------------------------- */
function srdCardLabels(table) {
  var $heads = $(table).children('thead').children('tr').last().children('th, td');
  if (!$heads.length) return;
  var cols = [];
  $heads.each(function () {
    var span = parseInt(this.getAttribute('colspan') || '1', 10);
    for (var k = 0; k < span; k++) cols.push(this);
  });
  $(table).children('tbody').children('tr').each(function () {
    var i = 0;
    $(this).children('td').each(function () {
      var th = cols[i];
      var span = parseInt(this.getAttribute('colspan') || '1', 10);
      i += span;
      // a td.action is the button row even where its header is missing
      if ($(this).hasClass('action')) $(this).addClass('srd-card-actions');
      if (!th || span > 1) return;
      if (!this.hasAttribute('data-label')) this.setAttribute('data-label', $.trim($(th).text()));
      var role = th.getAttribute('data-card') || ($(th).hasClass('action') ? 'actions' : '');
      if (role) $(this).addClass('srd-card-' + role);
    });
    // marks cards that open a page on tap (pointer, arrow, press feedback)
    $(this).toggleClass('srd-card-link', !!srdCardHref(this));
  });
}

/* -------------------------------------------------------------------------
   Phone cards: tapping anywhere on a card opens the record's own page. The
   page is the row's a[data-card-link] if it has one, else the link in the
   title cell, else the first other link outside the button row. Rows with
   none (lists that only edit in a pop-up) are left alone. Taps on a link,
   button or form field inside the card still do their own thing.
   ------------------------------------------------------------------------- */
var srdPhone = window.matchMedia('(max-width: 575.98px)');

function srdCardHref(tr) {
  var $tr = $(tr);
  var picks = [
    $tr.find('a[data-card-link]'),
    $tr.children('td.srd-card-title').find('a[href]'),
    $tr.children('td').not('.srd-card-actions, .srd-card-hide').find('a[href]')
  ];
  for (var i = 0; i < picks.length; i++) {
    var a = picks[i].filter(function () {
      var h = this.getAttribute('href') || '';
      return h !== '' && h.charAt(0) !== '#' && h.indexOf('javascript:') !== 0;
    }).get(0);
    if (a) return a.href;
  }
  return null;
}

$(document).on('click', 'table.srd-cards > tbody > tr', function (e) {
  if (!srdPhone.matches) return;
  if ($(e.target).closest('a, button, input, select, textarea, label, .srd-card-actions, .dropdown-menu').length) return;
  var href = srdCardHref(this);
  if (!href) return;
  if (e.metaKey || e.ctrlKey) { window.open(href, '_blank'); return; }
  window.location.href = href;
});

// Registered straight away (not on ready) so it also catches the first draw
// of tables a page sets up in its own scripts. DataTables' events bubble.
$(document).on('draw.dt', function (e, settings) {
  if (settings && $(settings.nTable).hasClass('srd-cards')) srdCardLabels(settings.nTable);
});
