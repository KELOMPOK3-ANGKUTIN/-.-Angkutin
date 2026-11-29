/* ========================================================
   PETA RUTE + LIVE TRACKING KURIR
   Leaflet + OpenStreetMap + Nominatim + OSRM.

   Dua garis rute OSRM:
   1. Posisi kurir (GPS asli) -> penjemputan  (ungu)
   2. Penjemputan -> tujuan                    (hijau)

   GPS memakai Geolocation API perangkat asli, bukan simulasi.
   Koordinat awal kurir dibaca dari database lewat api/lokasi.php.
   ======================================================== */
(function () {
  "use strict";

  if (!window.L) return;

  const containers = Array.from(document.querySelectorAll(".kurir-map"));
  if (!containers.length) return;

  const pembersih = [];

  const JEDA_KIRIM = 15000;   // Kirim GPS ke server tiap 15 detik.
  const JEDA_RUTE = 15000;    // Batas minimal permintaan OSRM rute kurir.
  const JARAK_RUTE = 40;      // Meter: rute dihitung ulang bila kurir bergeser.
  const WARNA_KURIR = "#7c3aed"; // Ungu: kurir -> penjemputan.
  const WARNA_UTAMA = "#16a34a"; // Hijau: penjemputan -> tujuan.

  function jeda(ms) {
    return new Promise(function (resolve) { setTimeout(resolve, ms); });
  }

  function setStatus(element, message, isError) {
    if (!element) return;
    element.textContent = message;
    element.classList.toggle("error", Boolean(isError));
  }

  function formatDurasi(detik) {
    detik = Math.round(Number(detik) || 0);
    if (detik < 60) return detik + " detik";

    const jam = Math.floor(detik / 3600);
    const menit = Math.round((detik % 3600) / 60);

    if (jam === 0) return menit + " menit";
    if (menit === 0) return jam + " jam";
    return jam + " jam " + menit + " menit";
  }

  function koordinatValid(lat, lng) {
    const a = Number(lat);
    const b = Number(lng);
    return isFinite(a) && isFinite(b)
      && a >= -90 && a <= 90
      && b >= -180 && b <= 180;
  }

  function jarakMeter(a, b) {
    const rad = Math.PI / 180;
    const dLat = (b.lat - a.lat) * rad;
    const dLng = (b.lng - a.lng) * rad;
    const la1 = a.lat * rad;
    const la2 = b.lat * rad;
    const h = Math.sin(dLat / 2) * Math.sin(dLat / 2)
      + Math.cos(la1) * Math.cos(la2)
      * Math.sin(dLng / 2) * Math.sin(dLng / 2);
    return 2 * 6371000 * Math.asin(Math.sqrt(h));
  }

  async function geocodeAddress(address) {
    // Proxy membersihkan format alamat dan memakai User-Agent Nominatim
    // yang valid. Query ganda "... Indonesia, Indonesia" tidak lagi gagal.
    const url = "../api/geocode.php?q=" + encodeURIComponent(address);

    const response = await fetch(url, {
      headers: { "Accept": "application/json" },
      credentials: "same-origin",
      cache: "no-store"
    });

    let hasil;
    try {
      hasil = await response.json();
    } catch (error) {
      throw new Error(
        "Respons geocoding bukan JSON (HTTP " + response.status + ")."
      );
    }

    if (!response.ok || !hasil.ok) {
      throw new Error(
        (hasil && hasil.pesan) || "Layanan geocoding tidak merespons."
      );
    }

    if (!koordinatValid(hasil.lat, hasil.lng)) {
      throw new Error("Koordinat hasil geocoding tidak valid.");
    }

    return {
      lat: Number(hasil.lat),
      lng: Number(hasil.lng),
      display: hasil.display_name || address
    };
  }

  async function reverseAddress(lat, lng) {
    try {
      const url = "../api/geocode.php?action=reverse"
        + "&lat=" + encodeURIComponent(lat)
        + "&lng=" + encodeURIComponent(lng);

      const response = await fetch(url, {
        headers: { "Accept": "application/json" },
        credentials: "same-origin",
        cache: "no-store"
      });

      let hasil;
      try {
        hasil = await response.json();
      } catch (error) {
        return "";
      }

      return response.ok && hasil.ok ? (hasil.display_name || "") : "";
    } catch (error) {
      return "";
    }
  }

  function popupMarker(judul, baris) {
    const isi = document.createElement("div");
    const kepala = document.createElement("strong");
    kepala.textContent = judul;
    isi.appendChild(kepala);

    (baris || []).forEach(function (teks) {
      if (!teks) return;
      const paragraf = document.createElement("div");
      paragraf.textContent = teks;
      isi.appendChild(paragraf);
    });

    return isi;
  }

  function popupKurir(lat, lng, alamat, sumber) {
    const baris = [];
    if (sumber) baris.push("Sumber: " + sumber);
    if (alamat) baris.push("Alamat: " + alamat);
    baris.push("Koordinat: " + lat.toFixed(6) + ", " + lng.toFixed(6));
    return popupMarker("Posisi kurir", baris);
  }

  function markerBulat(latlng, warna, popup) {
    return L.circleMarker(latlng, {
      radius: 8,
      color: "#ffffff",
      weight: 2,
      fillColor: warna,
      fillOpacity: 1
    }).bindPopup(popup);
  }

  // --------------------------------------------------------
  // OSRM: satu helper untuk kedua rute.
  // GeoJSON OSRM berformat [longitude, latitude]; Leaflet [lat, lng].
  // --------------------------------------------------------
  async function ambilRuteOSRM(awal, akhir, percobaan) {
    const url = "https://router.project-osrm.org/route/v1/driving/"
      + awal.lng + "," + awal.lat
      + ";"
      + akhir.lng + "," + akhir.lat
      + "?overview=full&geometries=geojson&alternatives=false";

    const jumlahCoba = percobaan || 1;
    let errorTerakhir = null;

    for (let i = 0; i < jumlahCoba; i++) {
      if (i > 0) await jeda(1000);

      try {
        const response = await fetch(url, {
          headers: { "Accept": "application/json" }
        });

        if (!response.ok) {
          throw new Error("Layanan rute tidak merespons.");
        }

        const hasil = await response.json();

        if (hasil.code !== "Ok" || !hasil.routes || !hasil.routes.length) {
          throw new Error("Rute jalan tidak ditemukan.");
        }

        const rute = hasil.routes[0];

        if (!rute.geometry || !Array.isArray(rute.geometry.coordinates)) {
          throw new Error("Geometri rute tidak tersedia.");
        }

        return {
          koordinat: rute.geometry.coordinates.map(function (titik) {
            return [titik[1], titik[0]];
          }),
          jarak: Number(rute.distance) || 0,
          durasi: Number(rute.duration) || 0
        };
      } catch (error) {
        errorTerakhir = error;
      }
    }

    throw errorTerakhir || new Error("Rute gagal diambil.");
  }

  function ringkasanRute(rute) {
    return (rute.jarak / 1000).toFixed(1) + " km, "
      + formatDurasi(rute.durasi);
  }

  function perbaruiStatusRute(state) {
    if (!state.ruteStatus) return;

    const bagian = [];
    if (state.infoRuteKurir) {
      bagian.push("Estimasi kurir → penjemputan: " + state.infoRuteKurir);
    }
    if (state.infoRuteUtama) {
      bagian.push("Penjemputan → tujuan: " + state.infoRuteUtama);
    }

    if (bagian.length) {
      setStatus(
        state.ruteStatus,
        bagian.join(" | ") + ". Sumber: OpenStreetMap + OSRM."
      );
    }
  }

  // Zoom hanya diulang bila diminta atau bila kurir keluar dari batas
  // terakhir yang dipakai, agar peta tidak bergeser terus tiap GPS update.
  function sesuaikanBatas(state, map, paksa) {
    const titik = [];

    if (state.markerKurir) titik.push(state.markerKurir.getLatLng());
    if (state.pickup) titik.push([state.pickup.lat, state.pickup.lng]);
    if (state.destination) {
      titik.push([state.destination.lat, state.destination.lng]);
    }
    if (state.ruteKurir) {
      titik.push.apply(titik, state.ruteKurir.getLatLngs());
    }
    if (state.ruteUtama) {
      titik.push.apply(titik, state.ruteUtama.getLatLngs());
    }

    if (!titik.length) return;

    const batasBaru = L.latLngBounds(titik);
    const diLuar = state.batasTerpakai
      && state.markerKurir
      && !state.batasTerpakai.contains(state.markerKurir.getLatLng());

    if (paksa || !state.batasTerpakai || diLuar) {
      map.fitBounds(batasBaru, { padding: [35, 35] });
      state.batasTerpakai = batasBaru;
    }
  }

  function pasangMarkerKurir(state, map, lat, lng, sumber) {
    if (!state.markerKurir) {
      state.markerKurir = markerBulat(
        [lat, lng],
        "#2463eb",
        popupKurir(lat, lng, state.alamatKurir, sumber)
      ).addTo(map);

      // Alamat GPS diambil sekali saja, tidak tiap kali posisi berubah.
      if (!state.reverseDicoba) {
        state.reverseDicoba = true;
        reverseAddress(lat, lng).then(function (alamat) {
          if (!alamat || state.ditutup || !state.markerKurir) return;
          state.alamatKurir = alamat;
          const posisi = state.markerKurir.getLatLng();
          state.markerKurir.setPopupContent(
            popupKurir(posisi.lat, posisi.lng, state.alamatKurir, sumber)
          );
        });
      }
    } else {
      // Marker yang sama digeser; marker penjemputan/tujuan tidak disentuh.
      state.markerKurir.setLatLng([lat, lng]);
      state.markerKurir.setPopupContent(
        popupKurir(lat, lng, state.alamatKurir, sumber)
      );
    }
  }

  // --------------------------------------------------------
  // RUTE KURIR -> PENJEMPUTAN
  // Dipanggil saat koordinat awal dari DB tersedia, lalu dari GPS dengan
  // pembatas: minimal 15 detik dan pergeseran minimal 40 meter.
  // --------------------------------------------------------
  async function perbaruiRuteKurir(state, map, paksa) {
    if (state.ditutup || !state.pickup || !state.markerKurir) return;

    const posisi = state.markerKurir.getLatLng();
    const kurir = { lat: posisi.lat, lng: posisi.lng };

    if (!koordinatValid(kurir.lat, kurir.lng)) {
      setStatus(state.gpsStatus,
        "Koordinat GPS kurir tidak valid: " + kurir.lat + ", " + kurir.lng,
        true);
      return;
    }

    if (!paksa) {
      if (
        state.koordinatRuteKurir
        && jarakMeter(state.koordinatRuteKurir, kurir) < JARAK_RUTE
      ) {
        return;
      }

      const sisa = JEDA_RUTE - (Date.now() - state.terakhirOsmr);
      if (sisa > 0) {
        if (state.timerRute === null) {
          state.timerRute = window.setTimeout(function () {
            state.timerRute = null;
            perbaruiRuteKurir(state, map, false);
          }, sisa);
        }
        return;
      }
    }

    if (state.sedangOsmrRuteKurir) {
      state.ruteKurirTertunda = true;
      return;
    }

    state.sedangOsmrRuteKurir = true;
    state.terakhirOsmr = Date.now();

    try {
      // Satu percobaan saja agar GPS yang cepat tidak membanjiri OSRM.
      const rute = await ambilRuteOSRM(kurir, state.pickup, 1);

      if (state.ditutup) return;

      if (state.ruteKurir) {
        state.ruteKurir.setLatLngs(rute.koordinat);
      } else {
        state.ruteKurir = L.polyline(rute.koordinat, {
          color: WARNA_KURIR,
          weight: 4,
          opacity: 0.9
        }).addTo(map);
      }

      state.koordinatRuteKurir = kurir;
      state.infoRuteKurir = ringkasanRute(rute);
      perbaruiStatusRute(state);
      sesuaikanBatas(state, map, paksa);
    } catch (error) {
      state.infoRuteKurir = "";
      perbaruiStatusRute(state);
      setStatus(state.gpsStatus,
        "Rute kurir ke penjemputan gagal: " + error.message, true);
    } finally {
      state.sedangOsmrRuteKurir = false;

      if (state.ruteKurirTertunda && !state.ditutup) {
        state.ruteKurirTertunda = false;
        perbaruiRuteKurir(state, map, false);
      }
    }
  }

  // --------------------------------------------------------
  // KOORDINAT AWAL DARI DATABASE (kurir_lat / kurir_lng)
  // Endpoint api/lokasi.php?action=get sudah memvalidasi session, role,
  // CSRF, kepemilikan pesanan, dan status aktif.
  // --------------------------------------------------------
  async function ambilKoordinatDatabase(container, state, map) {
    if (!state.trackingDiminta) return;

    const pesananId = container.dataset.pesananId || "";
    const csrf = container.dataset.csrf || "";

    try {
      const url = "../api/lokasi.php?action=get&pesanan_id="
        + encodeURIComponent(pesananId);

      const response = await fetch(url, {
        headers: {
          "Accept": "application/json",
          "X-CSRF-Token": csrf
        },
        credentials: "same-origin",
        cache: "no-store"
      });

      let hasil;
      try {
        hasil = await response.json();
      } catch (error) {
        throw new Error("Respons lokasi bukan JSON.");
      }

      if (!response.ok || !hasil.ok) {
        throw new Error(hasil.pesan || "Gagal membaca lokasi dari database.");
      }

      const data = hasil.data || {};

      if (data.lat === null || data.lng === null
        || data.lat === undefined || data.lng === undefined) {
        setStatus(state.gpsStatus,
          "Menunggu GPS kurir. Posisi belum tersedia di database maupun perangkat.");
        return;
      }

      if (!koordinatValid(data.lat, data.lng)) {
        setStatus(state.gpsStatus,
          "Koordinat GPS di database tidak valid: " + data.lat + ", " + data.lng,
          true);
        return;
      }

      state.koordinatDatabase = {
        lat: Number(data.lat),
        lng: Number(data.lng)
      };

      // GPS perangkat lebih baru; jangan menimpanya dengan data database.
      if (!state.markerKurir) {
        pasangMarkerKurir(
          state, map, state.koordinatDatabase.lat, state.koordinatDatabase.lng,
          "Database (terakhir " + (data.waktu || "-") + ")"
        );
        setStatus(state.gpsStatus,
          "Posisi dari database: " + (data.waktu || "-")
          + ". Menunggu GPS perangkat.");
      } else {
        setStatus(state.gpsStatus,
          "GPS perangkat aktif. Posisi database terakhir: "
          + (data.waktu || "-") + ".");
      }

      await perbaruiRuteKurir(state, map, true);
    } catch (error) {
      setStatus(state.gpsStatus,
        "Gagal membaca posisi kurir dari database: " + error.message, true);
    }
  }

  // --------------------------------------------------------
  // LIVE TRACKING GPS
  // --------------------------------------------------------
  function mulaiTracking(container, map, state) {
    if (container.dataset.tracking !== "1") return;

    const statusElement = container.querySelector(".tracking-status");
    const pesananId = container.dataset.pesananId || "";
    const csrf = container.dataset.csrf || "";

    state.trackingDiminta = true;

    if (!navigator.geolocation) {
      setStatus(statusElement,
        "Browser tidak mendukung Geolocation API.", true);
      return;
    }

    if (!pesananId || !csrf) {
      setStatus(statusElement,
        "Data tracking tidak lengkap. Muat ulang halaman.", true);
      return;
    }

    let watchId = null;
    let timerKirim = null;
    let sedangKirim = false;

    function hentikan(pesan) {
      if (!state.trackingAktif) return;
      state.trackingAktif = false;

      if (watchId !== null) navigator.geolocation.clearWatch(watchId);
      if (timerKirim !== null) window.clearInterval(timerKirim);
      if (state.timerRute !== null) window.clearTimeout(state.timerRute);

      if (pesan) setStatus(statusElement, pesan, true);
    }

    async function kirimPosisi() {
      if (!state.trackingAktif || sedangKirim || !state.posisiTerakhir) return;
      sedangKirim = true;

      setStatus(statusElement, "Mengirim posisi GPS ke server...");

      try {
        const body = new URLSearchParams();
        body.append("pesanan_id", pesananId);
        body.append("lat", state.posisiTerakhir.lat.toFixed(7));
        body.append("lng", state.posisiTerakhir.lng.toFixed(7));

        const response = await fetch("../api/lokasi.php?action=update", {
          method: "POST",
          headers: {
            "Content-Type": "application/x-www-form-urlencoded",
            "X-CSRF-Token": csrf
          },
          body: body,
          keepalive: true
        });

        const hasil = await response.json();

        if (!hasil.ok) {
          const pesan = hasil.pesan || "Lokasi gagal disimpan.";

          if (pesan.indexOf("Tugas tidak aktif") !== -1) {
            hentikan(
              "Live tracking dihentikan karena tugas sudah tidak aktif."
            );
            return;
          }

          throw new Error(pesan);
        }

        setStatus(statusElement,
          "Live tracking aktif (kirim tiap 15 detik). Terakhir diperbarui: "
          + (hasil.waktu || "baru saja") + ".");
      } catch (error) {
        setStatus(statusElement,
          "GPS diterima, tetapi gagal dikirim: " + error.message, true);
      } finally {
        sedangKirim = false;
      }
    }

    state.trackingAktif = true;
    setStatus(statusElement,
      "Menunggu izin lokasi perangkat untuk live tracking...");

    watchId = navigator.geolocation.watchPosition(
      function (posisi) {
        if (!state.trackingAktif || state.ditutup) return;

        const lat = posisi.coords.latitude;
        const lng = posisi.coords.longitude;

        if (!koordinatValid(lat, lng)) {
          setStatus(state.gpsStatus,
            "Koordinat GPS perangkat tidak valid: " + lat + ", " + lng, true);
          return;
        }

        state.posisiTerakhir = { lat: lat, lng: lng };

        pasangMarkerKurir(state, map, lat, lng, "GPS perangkat");
        setStatus(state.gpsStatus,
          "GPS perangkat aktif. Koordinat: "
          + lat.toFixed(6) + ", " + lng.toFixed(6) + ".");

        // Kirim koordinat ke server dan perbarui rute ke penjemputan.
        // perbaruiRuteKurir sudah memiliki pembatas agar tidak membanjiri OSRM.
        kirimPosisi();
        perbaruiRuteKurir(state, map, false);
      },
      function (error) {
        const pesan = error.code === 1
          ? "Izin lokasi ditolak. Live tracking tidak aktif."
          : "Lokasi GPS belum tersedia: " + error.message;

        setStatus(statusElement, pesan, true);
        setStatus(state.gpsStatus, pesan, true);

        if (error.code === 1) hentikan();
      },
      {
        enableHighAccuracy: true,
        maximumAge: 10000,
        timeout: 15000
      }
    );

    timerKirim = window.setInterval(kirimPosisi, JEDA_KIRIM);

    pembersih.push(function () {
      state.ditutup = true;
      state.trackingAktif = false;
      if (watchId !== null) navigator.geolocation.clearWatch(watchId);
      if (timerKirim !== null) window.clearInterval(timerKirim);
      if (state.timerRute !== null) window.clearTimeout(state.timerRute);
    });
  }

  async function initMap(container) {
    const canvas = container.querySelector(".peta-canvas");
    const statusElement = container.querySelector(".route-status");
    const gpsElement = container.querySelector(".gps-status");
    const pickupAddress = (container.dataset.pickup || "").trim();
    const destinationAddress = (container.dataset.destination || "").trim();

    if (!canvas || !pickupAddress || !destinationAddress) {
      setStatus(statusElement, "Alamat penjemputan atau tujuan belum tersedia.", true);
      return;
    }

    const map = L.map(canvas).setView([-6.2, 106.8], 10);

    L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", {
      maxZoom: 19,
      attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'
    }).addTo(map);

    const state = {
      map: map,
      ruteStatus: statusElement,
      gpsStatus: gpsElement,
      pickup: null,
      destination: null,
      markerKurir: null,
      ruteKurir: null,
      ruteUtama: null,
      infoRuteKurir: "",
      infoRuteUtama: "",
      alamatKurir: "",
      reverseDicoba: false,
      koordinatRuteKurir: null,
      koordinatDatabase: null,
      posisiTerakhir: null,
      terakhirOsmr: 0,
      sedangOsmrRuteKurir: false,
      ruteKurirTertunda: false,
      timerRute: null,
      batasTerpakai: null,
      trackingDiminta: false,
      trackingAktif: false,
      ditutup: false
    };

    container._petaState = state;

    // GPS dijalankan lebih awal agar marker kurir bisa tampil walaupun
    // geocoding/OSRM sedang bermasalah.
    mulaiTracking(container, map, state);
    setStatus(gpsElement, "Menunggu GPS kurir...");

    let pickup;

    // Penjemputan harus berhasil karena menjadi ujung rute kurir.
    try {
      setStatus(statusElement, "Mencari titik penjemputan...");

      pickup = await geocodeAddress(pickupAddress);
      state.pickup = pickup;

      markerBulat(
        [pickup.lat, pickup.lng],
        "#16a34a",
        popupMarker("Lokasi penjemputan", [
          "Alamat: " + pickupAddress,
          "Hasil peta: " + pickup.display
        ])
      ).addTo(map);

      sesuaikanBatas(state, map, true);
    } catch (error) {
      setStatus(statusElement,
        "Alamat penjemputan tidak ditemukan pada peta: " + error.message, true);
      return;
    }

    // Kegagalan geocoding tujuan TIDAK boleh memblokir rute kurir.
    try {
      setStatus(statusElement, "Mencari titik tujuan...");

      // Jeda agar permintaan ke proxy Nominatim tidak terlalu rapat.
      await jeda(1100);

      const destination = await geocodeAddress(destinationAddress);
      state.destination = destination;

      markerBulat(
        [destination.lat, destination.lng],
        "#e53935",
        popupMarker("Lokasi tujuan", [
          "Alamat: " + destinationAddress,
          "Hasil peta: " + destination.display
        ])
      ).addTo(map);

      sesuaikanBatas(state, map, true);
    } catch (error) {
      setStatus(statusElement,
        "Alamat tujuan tidak ditemukan pada peta: " + error.message, true);
    }

    // ------------------------------------------------------
    // RUTE PENJEMPUTAN -> TUJUAN (dihitung sekali, warna hijau)
    // ------------------------------------------------------
    if (state.destination) {
      try {
        setStatus(statusElement, "Menghitung rute penjemputan → tujuan...");

        const ruteUtama = await ambilRuteOSRM(pickup, state.destination, 2);

        state.ruteUtama = L.polyline(ruteUtama.koordinat, {
          color: WARNA_UTAMA,
          weight: 5,
          opacity: 0.85
        }).addTo(map);

        state.infoRuteUtama = ringkasanRute(ruteUtama);
        perbaruiStatusRute(state);
        sesuaikanBatas(state, map, true);
      } catch (error) {
        setStatus(statusElement,
          "Marker ditampilkan, tetapi rute penjemputan → tujuan gagal: "
          + error.message, true);
      }
    }

    // ------------------------------------------------------
    // RUTE KURIR -> PENJEMPUTAN (warna ungu)
    // Tetap dijalankan walau geocoding/rute tujuan gagal.
    // ------------------------------------------------------
    if (container.dataset.tracking === "1") {
      await ambilKoordinatDatabase(container, state, map);
    }
  }

  // Proses satu peta pada satu waktu agar geocoding tetap ramah server.
  let antrean = Promise.resolve();

  containers.forEach(function (container, index) {
    antrean = antrean.then(function () {
      return new Promise(function (resolve) {
        setTimeout(resolve, index === 0 ? 0 : 1200);
      });
    }).then(function () {
      return initMap(container);
    }).catch(function () {
      // Lanjut ke kartu berikutnya meski satu peta gagal dimuat.
    });
  });

  window.addEventListener("beforeunload", function () {
    pembersih.forEach(function (bersihkan) {
      bersihkan();
    });
  });
})();
