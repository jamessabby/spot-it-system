# S.P.O.T.-IT

**Smart Property Object Tracking and Inventory Technology**
*An IoT Integrated Surveillance System for Laboratory Item Tracking and Lost-and-Found Management inside DLSU-D CEAT Laboratory Rooms*
BSCpE Thesis · De La Salle University–Dasmariñas · Diosana, Pedrozo, Sabio

S.P.O.T.-IT watches registered zones in CEAT laboratory rooms through a Tapo TC65 IP camera.
It flags items that go missing, logs each event with snapshot evidence, and gives staff and
students a web dashboard to verify events and claim lost items.

| Part | Technology | Runs on |
|---|---|---|
| Web application | PHP 8.1+, MariaDB/MySQL (5 service databases), HTML/CSS/JS | XAMPP (local) or Hostinger |
| Detector | Python 3.13, OpenCV (classical CV), MobileNetV2 gatekeeper | Laptop / lab mini-PC beside the camera |

---

## Folder map

| Folder | Contents | Web-accessible |
|---|---|---|
| `assets/` | `css/` stylesheets · `js/` scripts · `images/` images and icons | Yes |
| `pages/` | User-facing pages (PHP rendering HTML); `partials/` holds the shared sidebar and login guard | Yes (`partials/` no) |
| `auth/` | Backend handlers and API endpoints (login, detections, claims, rooms, detector API). All SQL lives here | Yes (POST/GET endpoints) |
| `config/` | `env.php` settings, `env.local.php` private keys (not committed), security and mail helpers | No |
| `services/` | One data-access module per microservice database | No |
| `database/` | `schema/` table definitions · `migrations/` numbered upgrades · `setup/` fresh-install import files | No |
| `detector/` | `main.py` detection loop, A/B baseline, ROI tools, ONNX `models/`, `requirements.txt` | No |
| `data/` | Detector configuration shared with the website: `rois/`, `baselines/`, `metrics/`, control JSON | No |
| `uploads/` | Detection snapshots and claim photos (served through `auth/snapshot.php`) | Restricted |
| `runtime/`, `logs/` | Temporary state and logs, regenerated automatically | No |
| `scripts/` | Double-click Windows helpers (install packages, start detector, open site) | No |
| `deploy/` | `windows/` service installers · `docker/` container files | No |
| `tests/` | Automated checks (`php tests/test_*.php`, `python tests/test_yolo_helpers.py`) | No |
| `docs/` | Working documentation (deployment, testing, bug history). Temporary, safe to remove | No |

## Quick start (local XAMPP)

1. Place this folder at `C:\xampp\htdocs\spotit` and start **Apache** and **MySQL**.
2. In phpMyAdmin, import `database/setup/01_…`, `02_…`, then `03_…` (edit 03 first).
3. Run `scripts\install_python_packages.bat` once.
4. Open `http://localhost/spotit/pages/login.php` and sign in.
5. Run `scripts\start_detector.bat` and enter the room ID (e.g. `MLH305`).

Full instructions: the *New Laptop Setup Guide* that ships with this folder, and `docs/DEPLOYMENT_GUIDE.md` for hosting.
