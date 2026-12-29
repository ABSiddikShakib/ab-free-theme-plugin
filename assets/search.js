(function () {
  "use strict";
  var PAGE_SIZE = 50;
  var items = [];
  var filter = "all";
  var page = 1;
  var matches = [];

  var qEl = document.getElementById("abftp-q");
  if (!qEl) return;
  var listEl = document.getElementById("abftp-results");
  var countEl = document.getElementById("abftp-count");
  var statusEl = document.getElementById("abftp-status");
  var pagerEl = document.getElementById("abftp-pager");
  var modal = document.getElementById("abftp-modal");
  var form = document.getElementById("abftp-form");
  var formMsg = document.getElementById("abftp-form-msg");
  var submitBtn = document.getElementById("abftp-submit");

  function esc(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }

  function tokenScore(hay, tok) {
    var idx = hay.indexOf(tok);
    if (idx !== -1) return 1000 - idx * 2 - (hay.length - tok.length) * 0.01;
    if (tok.length < 3) return -1;
    var pos = 0, first = -1, last = -1, i, found;
    for (i = 0; i < tok.length; i++) {
      found = hay.indexOf(tok[i], pos);
      if (found === -1) return -1;
      if (first === -1) first = found;
      last = found;
      pos = found + 1;
    }
    var spread = last - first + 1;
    if (spread > tok.length * 4) return -1;
    return 400 - (spread - tok.length) * 8 - first;
  }

  function tokens() {
    return qEl.value.toLowerCase().split(/\s+/).filter(Boolean);
  }

  function runSearch() {
    var toks = tokens();
    matches = [];
    for (var i = 0; i < items.length; i++) {
      var it = items[i];
      if (filter !== "all" && it.c.indexOf(filter) === -1) continue;
      if (!toks.length) { matches.push({ it: it, score: 0 }); continue; }
      var score = 0, ok = true;
      for (var j = 0; j < toks.length; j++) {
        var s = tokenScore(it._hay, toks[j]);
        if (s < 0) { ok = false; break; }
        score += s;
      }
      if (ok) matches.push({ it: it, score: score });
    }
    if (toks.length) {
      matches.sort(function (a, b) {
        return b.score - a.score || a.it.n.localeCompare(b.it.n);
      });
    }
    page = 1;
    render(toks);
  }

  function highlight(name, toks) {
    var out = esc(name);
    toks.forEach(function (tok) {
      if (tok.length < 2) return;
      var re = new RegExp("(" + tok.replace(/[.*+?^${}()|[\]\\]/g, "\\$&") + ")", "ig");
      out = out.replace(re, "<mark>$1</mark>");
    });
    return out;
  }

  function badge(cat) {
    if (cat.indexOf("theme") !== -1 && cat.indexOf("plugin") !== -1) {
      return '<span class="abftp-badge abftp-badge-theme">Theme + Plugin</span>';
    }
    return '<span class="abftp-badge abftp-badge-' + esc(cat) + '">' + esc(cat) + "</span>";
  }

  function render(toks) {
    toks = toks || tokens();
    var total = matches.length;
    var pages = Math.max(1, Math.ceil(total / PAGE_SIZE));
    if (page > pages) page = pages;
    countEl.innerHTML = "<b>" + total.toLocaleString() + "</b> available";
    statusEl.textContent = total ? "" : "No match found. Try a shorter name — or contact us and we will check for you.";
    var start = (page - 1) * PAGE_SIZE;
    var html = "";
    matches.slice(start, start + PAGE_SIZE).forEach(function (m) {
      var it = m.it;
      var cats = it.g && it.g.length ? '<span class="abftp-cats">' + esc(it.g.join(" · ")) + "</span>" : "";
      html += "<li>" + badge(it.c)
        + '<span class="abftp-item-main"><span class="abftp-item-name">' + highlight(it.n, toks) + "</span>" + cats + "</span>"
        + '<span class="abftp-available">Available</span>'
        + '<button type="button" class="abftp-request" data-slug="' + esc(it.s) + '" data-name="' + esc(it.n) + '">Request free</button>'
        + "</li>";
    });
    listEl.innerHTML = html;
    pagerEl.hidden = pages <= 1;
    document.getElementById("abftp-pageinfo").textContent = "Page " + page + " of " + pages;
    document.getElementById("abftp-prev").disabled = page <= 1;
    document.getElementById("abftp-next").disabled = page >= pages;
  }

  var raf = 0;
  qEl.addEventListener("input", function () {
    cancelAnimationFrame(raf);
    raf = requestAnimationFrame(runSearch);
  });

  document.querySelectorAll(".abftp-chip").forEach(function (chip) {
    chip.addEventListener("click", function () {
      filter = chip.getAttribute("data-cat");
      document.querySelectorAll(".abftp-chip").forEach(function (c) {
        c.classList.toggle("is-active", c === chip);
      });
      runSearch();
    });
  });

  document.getElementById("abftp-prev").addEventListener("click", function () { page--; render(); });
  document.getElementById("abftp-next").addEventListener("click", function () { page++; render(); });

  listEl.addEventListener("click", function (e) {
    var btn = e.target.closest(".abftp-request");
    if (!btn) return;
    document.getElementById("abftp-item-slug").value = btn.getAttribute("data-slug");
    document.getElementById("abftp-modal-item").textContent = btn.getAttribute("data-name");
    formMsg.textContent = "";
    formMsg.className = "abftp-form-msg";
    modal.hidden = false;
    var nameInput = form.querySelector('[name="user_name"]');
    if (nameInput) nameInput.focus();
  });

  modal.addEventListener("click", function (e) {
    if (e.target.closest("[data-abftp-close]")) modal.hidden = true;
  });
  document.addEventListener("keydown", function (e) {
    if (e.key === "Escape") modal.hidden = true;
  });

  form.addEventListener("submit", function (e) {
    e.preventDefault();
    submitBtn.disabled = true;
    submitBtn.textContent = "Sending…";
    formMsg.textContent = "";
    var data = new FormData(form);
    data.append("action", "abftp_request");
    data.append("nonce", window.ABFTP.nonce);
    fetch(window.ABFTP.ajaxUrl, { method: "POST", body: data, credentials: "same-origin" })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        var msg = res && res.data && res.data.message ? res.data.message : "Something went wrong. Please try again.";
        formMsg.textContent = msg;
        formMsg.className = "abftp-form-msg " + (res && res.success ? "is-ok" : "is-error");
        if (res && res.success) form.reset();
      })
      .catch(function () {
        formMsg.textContent = "Network error. Please try again.";
        formMsg.className = "abftp-form-msg is-error";
      })
      .then(function () {
        submitBtn.disabled = false;
        submitBtn.textContent = "Send free request";
      });
  });

  fetch(window.ABFTP.catalogUrl)
    .then(function (r) {
      if (!r.ok) throw new Error(r.status);
      return r.json();
    })
    .then(function (data) {
      items = data.map(function (it) {
        it._hay = (it.n + " " + it.s + " " + (it.g || []).join(" ")).toLowerCase();
        return it;
      });
      var themes = items.filter(function (i) { return i.c.indexOf("theme") !== -1; }).length;
      var plugins = items.filter(function (i) { return i.c.indexOf("plugin") !== -1; }).length;
      document.querySelector('[data-cat="all"]').textContent = "All (" + items.length.toLocaleString() + ")";
      document.querySelector('[data-cat="theme"]').textContent = "Themes (" + themes.toLocaleString() + ")";
      document.querySelector('[data-cat="plugin"]').textContent = "Plugins (" + plugins.toLocaleString() + ")";
      qEl.placeholder = "Search " + items.length.toLocaleString() + " themes & plugins… e.g. Elementor Pro, Astra";
      runSearch();
    })
    .catch(function () {
      countEl.textContent = "";
      statusEl.textContent = "Catalog could not be loaded. Please refresh the page.";
    });
})();
