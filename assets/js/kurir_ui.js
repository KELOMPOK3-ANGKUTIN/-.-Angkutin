/* ========================================================
   INTERAKSI SIDEBAR HALAMAN KURIR
   - Toggle sidebar pada layar kecil.
   - Active state mengikuti halaman/anchor yang sedang dibuka.
   ======================================================== */
(function () {
  "use strict";

  const shell = document.querySelector(".kurir-shell");
  if (!shell) return;

  const toggle = document.querySelector(".sidebar-toggle");
  const overlay = document.querySelector(".sidebar-overlay");
  const closeButton = document.querySelector(".sidebar-close");

  function bukaSidebar() {
    shell.classList.add("sidebar-open");
    document.body.classList.add("sidebar-open");
    if (toggle) toggle.setAttribute("aria-expanded", "true");
  }

  function tutupSidebar() {
    shell.classList.remove("sidebar-open");
    document.body.classList.remove("sidebar-open");
    if (toggle) toggle.setAttribute("aria-expanded", "false");
  }

  if (toggle) {
    toggle.addEventListener("click", function () {
      if (shell.classList.contains("sidebar-open")) {
        tutupSidebar();
      } else {
        bukaSidebar();
      }
    });
  }

  if (closeButton) closeButton.addEventListener("click", tutupSidebar);
  if (overlay) overlay.addEventListener("click", tutupSidebar);

  document.querySelectorAll(".sidebar-nav a, .logout-link")
    .forEach(function (link) {
      link.addEventListener("click", tutupSidebar);
    });

  document.addEventListener("keydown", function (event) {
    if (event.key === "Escape") tutupSidebar();
  });

  window.addEventListener("resize", function () {
    if (window.innerWidth > 1024) tutupSidebar();
  });

  // "dashboard" dan "daftar-tugas" sengaja dipetakan ke menu Daftar Tugas
  // agar bookmark lama tidak membuat sidebar kehilangan active state.
  const petaMenu = {
    "daftar-tugas": "tugas",
    "tugas": "tugas",
    "dashboard": "tugas",
    "status-pesanan": "status",
    "tugas-dijalankan": "status",
    "tugas-yang-dijalankan": "status",
    "status": "status",
    "profil": "profil",
    "ganti-password": "password",
    "password": "password"
  };

  function sinkronkanMenuDariHash() {
    const hash = (window.location.hash || "").replace("#", "");
    const menuAktif = petaMenu[hash];
    if (!menuAktif) return;

    document.querySelectorAll(".sidebar-nav a").forEach(function (link) {
      link.classList.toggle("active", link.dataset.menu === menuAktif);
    });
  }

  window.addEventListener("hashchange", sinkronkanMenuDariHash);
  sinkronkanMenuDariHash();
})();
