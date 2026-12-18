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

## Example

Space savings after doing two pool expansions and then running the plugin:

![ZFS Rewrite finished, with 1.406T more free space](https://github.com/Squidly271/plugin-repository/raw/master/zfs.rewrite.png)
