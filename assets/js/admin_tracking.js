/* ========================================================
   LIVE TRACKING KURIR — TAMPILAN ADMIN
   Mengambil koordinat GPS terbaru dari api/lokasi.php dan
   menggambar marker Leaflet tanpa me-refresh halaman.
   ======================================================== */
(function () {
  "use strict";

  if (!window.L) return;

  const container = document.getElementById("admin-tracking");
  if (!container) return;

  const statusElement = document.getElementById("admin-tracking-status");
  const listElement = document.getElementById("admin-tracking-list");
  const csrf = container.dataset.csrf || "";
  const JEDA_POLL = 15000; // 15 detik.

  function setStatus(pesan, isError) {
    if (!statusElement) return;
    statusElement.textContent = pesan;
    statusElement.classList.toggle("error", Boolean(isError));
  }

  function escapeHtml(nilai) {
    return String(nilai == null ? "" : nilai)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#039;");
  }

  const map = L.map(container).setView([-6.2, 106.8], 5);

  L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", {
    maxZoom: 19,
    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'
  }).addTo(map);

  const layerKurir = L.layerGroup().addTo(map);
  const markerKurir = Object.create(null);
  let tandaTerakhir = "";

  function gambar(data) {
    if (listElement) {
      listElement.innerHTML = "";
    }

    if (!data.length) {
      Object.keys(markerKurir).forEach(function (id) {
        layerKurir.removeLayer(markerKurir[id]);
        delete markerKurir[id];
      });

      setStatus(
        "Belum ada kurir yang mengirim lokasi. Posisi akan muncul otomatis "
        + "saat kurir memulai tugas dan memberikan izin lokasi."
      );
      map.setView([-6.2, 106.8], 5);
      return;
    }

    const titik = [];
    const idTerlihat = Object.create(null);
    const jumlahSebelum = Object.keys(markerKurir).length;
    let markerBaru = false;
    let waktuTerbaru = "";

    data.forEach(function (item) {
      const lat = Number(item.lat);
      const lng = Number(item.lng);

      if (!isFinite(lat) || !isFinite(lng)) return;

      const kunci = String(item.id);
      idTerlihat[kunci] = true;

      if (item.waktu && item.waktu > waktuTerbaru) {
        waktuTerbaru = item.waktu;
      }

      const nama = escapeHtml(item.kurir || "Kurir");
      const pelanggan = escapeHtml(item.pelanggan || "-");
      const kendaraan = escapeHtml(item.kendaraan || "-");
      const waktu = escapeHtml(item.waktu || "baru saja");

      let marker = markerKurir[kunci];

      if (!marker) {
        marker = L.circleMarker([lat, lng], {
          radius: 9,
          color: "#ffffff",
          weight: 2,
          fillColor: "#ff9d35",
          fillOpacity: 1
        }).addTo(layerKurir);

        markerKurir[kunci] = marker;
        markerBaru = true;
      } else {
        // Marker yang sama digeser ke koordinat terbaru.
        marker.setLatLng([lat, lng]);
      }

      marker.bindPopup(
        "<strong>Pesanan #" + escapeHtml(item.id) + "</strong><br>"
        + "Kurir: " + nama + "<br>"
        + "Pelanggan: " + pelanggan + "<br>"
        + "Kendaraan: " + kendaraan + "<br>"
        + "Diperbarui: " + waktu
      );

      titik.push([lat, lng]);

      if (listElement) {
        const baris = document.createElement("li");
        const judul = document.createElement("strong");

        judul.textContent = "#" + item.id + " — " + (item.kurir || "Kurir");
        baris.appendChild(judul);
        baris.appendChild(document.createElement("br"));

        const detail = document.createElement("span");
        detail.className = "waktu";
        detail.textContent = (item.pelanggan || "-")
          + " • " + (item.kendaraan || "-")
          + " • diperbarui " + (item.waktu || "baru saja");
        baris.appendChild(detail);

        listElement.appendChild(baris);
      }
    });

    Object.keys(markerKurir).forEach(function (id) {
      if (!idTerlihat[id]) {
        layerKurir.removeLayer(markerKurir[id]);
        delete markerKurir[id];
      }
    });

    // Pandangan peta hanya diubah saat jumlah marker berubah supaya
    // pergerakan marker tidak menggeser peta terus-menerus.
    if (markerBaru || titik.length !== jumlahSebelum) {
      if (titik.length > 1) {
        map.fitBounds(titik, { padding: [35, 35] });
      } else if (titik.length === 1) {
        map.setView(titik[0], 13);
      }
    }

    setStatus(
      "Live tracking aktif. Lokasi terakhir diperbarui: "
      + (waktuTerbaru || "baru saja") + "."
    );
  }

  async function muatLokasi() {
    if (!csrf) {
      setStatus("Token keamanan tidak tersedia. Muat ulang halaman.", true);
      return;
    }

    try {
      const response = await fetch("../api/lokasi.php?action=get_all", {
        method: "GET",
        headers: {
          "Accept": "application/json",
          "X-CSRF-Token": csrf
        },
        credentials: "same-origin",
        cache: "no-store"
      });

      const hasil = await response.json();

      if (!hasil.ok) {
        throw new Error(hasil.pesan || "Lokasi tidak dapat diambil.");
      }

      const data = hasil.data || [];
      const tanda = JSON.stringify(data);

      // Hindari menggeser peta bila koordinat tidak berubah.
      if (tanda !== tandaTerakhir) {
        tandaTerakhir = tanda;
        gambar(data);
      }
    } catch (error) {
      setStatus(
        "Gagal memuat lokasi kurir: " + error.message,
        true
      );
    }
  }

  muatLokasi();
  window.setInterval(muatLokasi, JEDA_POLL);
})();
