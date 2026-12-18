# ZFS Rewrite

Unraid plugin that runs `zfs rewrite` from **Tools → ZFS Rewrite**.

Use it after you change compression or other dataset settings that only apply to new writes. Use it after a pool expansion when you want to reclaim wasted space or move data onto a better layout.

The plugin walks a chosen path on a ZFS volume, builds a file list, then rewrites each file with OpenZFS `zfs rewrite`. Progress, free-space change, errors, and ETA stay on the page while the run is active.

## Requirements

- Unraid 7.0.0 or newer
- At least one imported ZFS pool with a mounted dataset
- Array started (the page shows a notice while the array is stopped)
- OpenZFS `zfs` available on the system (`zfs rewrite` support)

Do not point this tool at `/mnt/user` or `/mnt/disk*`. Those paths are not ZFS dataset mountpoints. Use a real ZFS mount such as `/mnt/cache` or `/mnt/your-pool/...`.

## Install

### Community Applications

Install **ZFS Rewrite** from Community Applications. Updates also arrive there after each release lands on `main`.

### Manual plugin URL

```text
https://raw.githubusercontent.com/Squidly271/zfs.rewrite/main/plugins/zfs.rewrite.plg
```

Paste that URL into **Plugins → Install Plugin**.

## Using the page

1. Start the array.
2. Open **Tools → ZFS Rewrite**.
3. Choose a **Root path** on a ZFS volume (or **Custom** and browse).
4. Set minimum size, order, sleep, and physical rewrite as needed.
5. Click **Save**, then **Start**.

### Run controls

| Control | What it does |
| --- | --- |
| **Start** | Begins a new rewrite of the saved path |
| **Resume** | Continues an unfinished run from the saved marker |
| **Start over** | Clears progress and starts again from the beginning |
| **Stop** | Stops after the current file finishes |
| **Pool Information** | Shows allocated space, free space, and fragmentation for every pool |

**Resume when the array starts** restarts an unfinished run after the array comes online. A run you stopped on the page stays stopped. A finished run stays finished.

If you change settings while a run is paused or stopped, Save asks before it wipes progress. **Default** clears a paused or stopped run. Start, Resume, and Start over ask you to save or cancel unsaved settings first.

### Array stop

When the array is stopping, the plugin waits for the current file to finish before Unraid continues. That avoids cutting off an in-progress `zfs rewrite`.

### Degraded pools

A rewrite will not start while the target pool health is `DEGRADED`. Fix the pool first.

## Settings

| Setting | Meaning |
| --- | --- |
| **Root path** | Directory to walk. Must be on a ZFS volume. Custom path browses those volumes. |
| **Minimum size** | Minimum file size to rewrite. Auto selects based upon `recordsize × data drives × 1.5` on raidz, and `recordsize × 1.5` otherwise. Each file is compared with its own dataset. You can also pass a size such as `512K`, `1M`, or `2G`. Auto is usually the correct option, as files smaller than the calculated size do not gain any space or performance improvements. |
| **Rewrite order** | **Largest to smallest** or **Oldest to newest**. |
| **Apply order to** | **Entire tree** sorts every file together. **Individual folders** sorts each top-level folder, then rewrites that folder before the next. |
| **Sleep between files (ms)** | Wait this many milliseconds after each rewrite returns. Use `0` for no wait. |
| **Physical rewrite** | Passes `-P` to `zfs rewrite`. That keeps logical birth times so rewritten blocks are less likely to inflate incremental send streams. Raw encrypted sends with `zfs send -w` still include rewritten blocks. |

The plugin does not use snapshot-skip or similar options that would change which files are eligible beyond the settings above.

## Status display

While a run is active you see:

- Phase: Scanning, Running, Stopping, Finished, Stopped, Paused, Idle, or Offline
- Progress bar and percent
- **Started**, **Elapsed**, **Remaining** (`About Xm`), and **Estimated finish**
- **Starting / Current Pool Allocation** and **Difference** (change in free space since the run started)
- **Bytes done** (size, percent, and average rate over time so far), **Bytes remaining**
- **Files done**, **Files remaining**, **Current file**
- **Errors** (click when non-zero to open the failed-file list)

Info tips on the page explain Resume, Difference, and the Bytes done rate.

Status is published over nchan so every open tab stays in sync. The first file after a scan publishes right away so the page does not wait for the next background pass.

## Repository layout

```text
plugins/zfs.rewrite.plg          Installer and change log (version + package MD5)
archive/zfs.rewrite-*-x86_64-1.txz
source/zfs.rewrite/usr/local/emhttp/plugins/zfs.rewrite/
  ZfsRewrite.page                Tools page
  include/common.php             Shared helpers and status shape
  scripts/                       Control, rewrite worker, publisher, browse, pools
  styles/zfs.rewrite.css
  event/                         Array start / stop hooks
  README.md                      Short Community Applications blurb
tests/regressions.php            Regression checks, not packaged
pkg_build.sh                     Build the .txz from source/
copy_to_git.sh                   Pull live files from an Unraid host into source/
```

## Build a package

1. Put the plugin files under `source/zfs.rewrite/...` (edit there, or pull with `./copy_to_git.sh`).
2. Set `<!ENTITY version "...">` in `plugins/zfs.rewrite.plg`.
3. Run `./pkg_build.sh`.
4. Put the printed MD5 into `<!ENTITY md5 "...">`.
5. Add a `###version` section under `<CHANGES>`.

The `.plg` downloads the matching archive from:

```text
https://raw.githubusercontent.com/Squidly271/zfs.rewrite/main/archive/
```

## License

Copyright 2026 Andrew Zawadzki.

This project is licensed under the [GNU General Public License v2.0](LICENSE).
