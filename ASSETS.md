# WordPress.org listing assets (`.wordpress-org/`)

Files in `.wordpress-org/` go to the plugin's SVN `/assets` folder (not into the plugin zip). Every file in the folder is uploaded, so keep only the files below in it.

| File | Size | Content |
|---|---|---|
| `icon-128x128.png` | 128×128 | Lime Tappd mark on navy |
| `icon-256x256.png` | 256×256 | Retina icon |
| `banner-772x250.png` | 772×250 | "Grow repeat sales. On autopilot." |
| `banner-1544x500.png` | 1544×500 | Retina banner |
| `screenshot-1.png` | 1600×900 | Channels: email, push, SMS, on-site |
| `screenshot-2.png` | 1600×900 | Win back abandoned carts |
| `screenshot-3.png` | 1600×900 | Drag-and-drop journeys |
| `screenshot-4.png` | 1600×900 | Segments |
| `screenshot-5.png` | 1600×900 | Customer timeline |
| `screenshot-6.png` | 1600×900 | Popups |

Screenshot captions come from the `== Screenshots ==` section of `readme.txt`, in order.

The original full-size images live in `listing-source/` (git-ignored). The icon is the logo mark from `apps/front/public/tappd_faivon.png`, recoloured to the brand lime (#C4F880) on navy (#02233C). The banner is a crop of `Grow Repeat Sales on Autopilot.png` on the same navy.

Changing only these images or `readme.txt` does not need a new plugin version: commit to SVN `assets/` or `trunk/readme.txt` with the same `Stable tag`.
