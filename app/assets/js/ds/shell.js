/* ============================================================================
   ISP SYSTEM — DESIGN SYSTEM :: APP SHELL BEHAVIOUR
   ----------------------------------------------------------------------------
   Owns the one interactive thing the old code never solved: navigation on a
   phone. theme.css parked .sidebar at left:-260px below 960px, but nothing
   ever set .active, so the hamburger only toggled the *desktop* icon rail and
   the menu was simply unreachable on a handset.

   Three responsibilities:
     1. One toggle button, two behaviours — drawer on narrow, icon rail on wide.
     2. Submenu accordion (single source, so it can't double-bind).
     3. Theme class restore, kept in sync with topbar.php's toggle.

   No dependencies. Loaded with `defer` from footer.php.
   ========================================================================= */
(function () {
  "use strict";

  var DRAWER_BP = "(max-width: 1024px)";

  var body      = document.body;
  var nav       = document.querySelector(".novsidebar");
  var toggle    = document.getElementById("sidebarToggle");
  var backdrop  = document.querySelector(".ds-backdrop");
  var mq        = window.matchMedia(DRAWER_BP);

  function isNarrow() { return mq.matches; }

  /* ── Accordion state ──────────────────────────────────────────────────────
     The section you are IN stays open across navigation. Every page tells the
     sidebar which group is active (server-rendered `open` class +
     data-sb-active="1" in sidebar.php), so the menu always mirrors "where am
     I". We deliberately do NOT persist an open/closed choice to localStorage:
     a saved "everything closed" value used to override the server's active
     group on the next page, which is exactly why the menu collapsed every time
     you clicked a sub-link.

     In-memory `_sbOpenKey` only tracks the user's *current* manual choice so
     the icon rail can restore it; it is reset by the server on every load. */
  function sbGroups() {
    return Array.prototype.slice.call(
      document.querySelectorAll(".sb-item[data-sb-group]")
    );
  }

  function sbCloseAll() {
    sbGroups().forEach(function (el) {
      el.classList.remove("open");
      var l = el.querySelector(".sb-link");
      if (l) l.setAttribute("aria-expanded", "false");
    });
  }

  function sbOpenGroup(key) {
    sbCloseAll();
    if (!key) return;
    sbGroups().forEach(function (el) {
      if (el.getAttribute("data-sb-group") !== key) return;
      el.classList.add("open");
      var l = el.querySelector(".sb-link");
      if (l) l.setAttribute("aria-expanded", "true");
    });
  }

  /* The group the server marked as the active section. */
  function sbActiveGroup() {
    var active = document.querySelector(".sb-item[data-sb-active='1']");
    return active ? active.getAttribute("data-sb-group") : null;
  }

  var _sbOpenKey = sbActiveGroup() || "";

  /* Snap to the server's active group — this is what keeps the current
     section open after navigating to any sub-page inside it. */
  function sbSyncFromServer() {
    _sbOpenKey = sbActiveGroup() || "";
    sbOpenGroup(_sbOpenKey);
  }

  /* ── Drawer ─────────────────────────────────────────────────────────────── */

  function drawerOpen() {
    return nav ? nav.classList.contains("is-open") : false;
  }

  function openDrawer() {
    if (!nav) return;
    nav.classList.add("is-open");
    if (backdrop) backdrop.classList.add("is-on");
    body.classList.add("ds-drawer-open");
    if (toggle) toggle.setAttribute("aria-expanded", "true");
    /* Move focus into the drawer so keyboard users land in the menu */
    var first = nav.querySelector("a, button");
    if (first) first.focus({ preventScroll: true });
  }

  function closeDrawer(returnFocus) {
    if (!nav) return;
    nav.classList.remove("is-open");
    if (backdrop) backdrop.classList.remove("is-on");
    body.classList.remove("ds-drawer-open");
    if (toggle) {
      toggle.setAttribute("aria-expanded", "false");
      if (returnFocus) toggle.focus({ preventScroll: true });
    }
  }

  /* ── Icon rail (desktop only) ───────────────────────────────────────────── */

  function setRail(collapsed) {
    body.classList.toggle("sb-icons", collapsed);
    /* A collapsed rail cannot show an expanded submenu — hide it. Expanding
       the rail restores whatever section is current (manual choice, or the
       server's active section if nothing was manually opened). */
    if (collapsed) {
      sbCloseAll();
    } else {
      sbOpenGroup(_sbOpenKey || sbActiveGroup() || "");
    }
    try { localStorage.setItem("sb_state", collapsed ? "icons" : "full"); } catch (e) {}
  }

  /* Restore the saved desktop preference before first paint of the shell.
     header.php already stashed it on <html>; promote it to <body>. */
  try {
    if (localStorage.getItem("sb_state") === "icons") body.classList.add("sb-icons");
    document.documentElement.classList.remove("sb-pre-icons");
    document.documentElement.removeAttribute("data-theme");
  } catch (e) {}

  if (toggle) {
    toggle.setAttribute("aria-expanded", isNarrow() ? drawerOpen() : "true");
    toggle.setAttribute("aria-controls", "sidebar1");

    toggle.addEventListener("click", function () {
      if (isNarrow()) {
        drawerOpen() ? closeDrawer(true) : openDrawer();
      } else {
        setRail(!body.classList.contains("sb-icons"));
      }
    });
  }

  if (backdrop) {
    backdrop.addEventListener("click", function () { closeDrawer(true); });
  }

  /* Esc closes the drawer — expected on every sheet/overlay pattern */
  document.addEventListener("keydown", function (e) {
    if (e.key === "Escape" && drawerOpen()) closeDrawer(true);
  });

  /* Navigating away should not leave the drawer open behind the new page */
  if (nav) {
    nav.addEventListener("click", function (e) {
      var link = e.target.closest ? e.target.closest("a") : null;
      if (link && isNarrow()) closeDrawer(false);
    });
  }

  /* Crossing the breakpoint invalidates whatever state was active */
  function onBreakpoint() {
    if (!isNarrow()) closeDrawer(false);
    if (toggle) toggle.setAttribute("aria-expanded", isNarrow() ? drawerOpen() : "true");
  }
  if (mq.addEventListener) mq.addEventListener("change", onBreakpoint);
  else if (mq.addListener) mq.addListener(onBreakpoint);

  /* ── Submenu accordion ────────────────────────────────────────────────────
     One group open at a time, and the group you are IN stays open. Clicking a
     sub-link just navigates — it never collapses the menu, because the
     destination page re-renders its own section open (sbSyncFromServer runs on
     every load). Clicking a different section header switches to that section.
     A manually-collapsed section springs back open as soon as you land on a
     page inside it, since the server re-asserts the active group each time. */

  sbSyncFromServer();

  sbGroups().forEach(function (item) {
    var link = item.querySelector(".sb-link");
    var sub  = item.querySelector(".sb-sub");
    if (!link || !sub) return;

    var key = item.getAttribute("data-sb-group");

    link.setAttribute("role", "button");
    link.setAttribute("tabindex", "0");
    link.setAttribute("aria-expanded", item.classList.contains("open") ? "true" : "false");

    function flip() {
      /* In icon-rail mode a group has nowhere to expand into; send the user
         to the group's first destination instead of doing nothing. */
      if (body.classList.contains("sb-icons") && !isNarrow()) {
        var href = sub.querySelector("a");
        if (href) window.location.href = href.getAttribute("href");
        return;
      }
      var wasOpen = item.classList.contains("open");
      var next = wasOpen ? "" : key;
      sbOpenGroup(next);
      _sbOpenKey = next;
    }

    link.addEventListener("click", function (e) {
      e.preventDefault();
      flip();
    });
    link.addEventListener("keydown", function (e) {
      if (e.key === "Enter" || e.key === " ") { e.preventDefault(); flip(); }
    });
  });

  /* Sub-link navigation needs no open-state handling: the browser loads the
     destination page, sidebar.php marks that section active, and
     sbSyncFromServer() above opens it. On narrow screens the anchor handler
     near the top slides the drawer away. */

  /* ── Profile menu: close on Escape as well as outside click ─────────────── */
  var profile = document.getElementById("profileBtn");
  if (profile) {
    document.addEventListener("keydown", function (e) {
      if (e.key === "Escape" && profile.classList.contains("open")) {
        profile.classList.remove("open");
        profile.focus({ preventScroll: true });
      }
    });
  }
})();
