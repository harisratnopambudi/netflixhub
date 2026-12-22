# Netflix Access Hub

Dashboard untuk menampilkan kode akses Netflix secara otomatis dari Gmail.

## ✨ Fitur

- **Kode OTP** - Login verification codes
- **Kode Akses Sementara** - Temporary access codes dengan info peminta
- **Link Household** - Update household links

## Setup (hosting cPanel)

1. Upload semua file situs ke folder subdomain `netflixhub.harisdevlab.my.id`.
2. Di luar folder situs, buat `netflixhub-data/admin-awal.txt` berisi email admin pertama.
3. Cron harian: `php ~/netflixhub.harisdevlab.my.id/cron.php` (cadangan database + pengingat).
4. Login di `/admin.html`, buka Pengaturan, isi token Fonnte dan password Netflix.

## Struktur

- `index.html`, `script.js` - halaman kode akses (membaca Cloudflare Worker / Apps Script)
- `admin.html`, `admin.js` - halaman admin
- `api.php`, `lib.php` - API dan database SQLite
- `cron.php` - tugas harian
- `~/netflixhub-data/` - database dan cadangan, jangan dipindah ke folder publik

Jangan simpan token atau password di repo ini.

---
Build by **Haris Ratno Pambudi**
