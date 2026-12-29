# Seed Mover

Seed Mover is an Unraid plugin that lets each torrent leave your cache pool as soon as it has seeded enough, and not before. It works with the Mover Tuning plugin, which still does all the moving.

**Contents:** [Why it exists](#why-it-exists) · [How it works](#how-it-works) · [What decides whether a file moves](#what-decides-whether-a-file-moves) · [What has been tested](#what-has-been-tested) · [Requirements](#requirements) · [Installation](#installation) · [Setup](#setup) · [Reading Preview](#reading-preview) · [Settings](#settings) · [Troubleshooting](#troubleshooting) · [Updating and removing](#updating-and-removing) · [Development](#development) · [License](#license)

## Why it exists

A common Unraid setup downloads to a fast cache pool and moves the files to the array later. Torrents make the timing awkward. Private trackers usually ask you to seed until you reach a certain ratio or have seeded for a certain time, and you want that to happen from the pool, where it doesn't keep an array disk spinning.

Mover Tuning gives you good control over when files move, but its rules are about files: their age, their size, how full the pool is. It can't know how a torrent is doing. The usual workaround is an age rule, such as "move files older than 14 days", which keeps everything for 14 days. A torrent that reached its ratio on the first evening takes up pool space for two more weeks, although it is already done.

Your torrent client knows exactly which torrents are done. Seed Mover brings that knowledge to Mover Tuning, so the decision is made for each file.

It does this without becoming another mover. Seed Mover never copies, moves or deletes your media. Mover Tuning runs unmodified, on its own schedule and with its own thresholds, and Seed Mover uses two features it already has: an ignore list, and scripts that run before and after each move.

## How it works

Mover Tuning can read a text file of files and folders to leave alone. Seed Mover writes that file.

1. **Between runs, the list holds every share you watch.** Nothing in them can move by Mover Tuning's normal rules.
2. **Mover Tuning starts a run and calls Seed Mover's before script.** Seed Mover asks your torrent client for each torrent's ratio, seeding time and files, and compares them with your rules.
3. **Seed Mover writes a new list** with only the files that have to stay. Finished torrents that are about to move are stopped, so that their files are no longer in use.
4. **Mover Tuning moves what is not on the list**, following its own thresholds and settings.
5. **Mover Tuning calls the after script.** Seed Mover puts the list back to holding everything, and starts the stopped torrents that still have files on the pool.

The order matters. The list holds everything before Seed Mover asks its first question, and it only opens up once every answer makes sense. If the client is down, the login is wrong, or a path doesn't lead to a real file, the list stays closed, the watched shares sit out that run, and you get an Unraid notification. A problem in Seed Mover is meant to delay a move, never to cause one.

This protection reaches as far as Mover Tuning's ignore list does. A few functions skip that list, and [step 3 of the setup](#3-turn-off-what-skips-the-list) turns them off.

## What decides whether a file moves

### Torrents

A torrent is finished when it reaches the ratio you set, 1.00 by default, or the seeding time you set, 14 days by default. You can require both instead, or set one of them to `0` to ignore it. The seeding time is the time the client counts as seeding, not the age of the files.

A torrent that is still downloading, or that the client is checking, always stays.

### Hardlinks and shared files

Media managers such as Sonarr and Radarr can hardlink a download into your library, so that one file on disk has two names. Seed Mover recognizes these names as the same file and treats them alike: if the torrent has to stay, so does the library's name for it. List both shares under **Shares to watch** if your hardlinks cross from one share to another.

Two torrents can also use the same file, as with cross-seeding. Such a file stays until every torrent that uses it is finished.

### Files that belong to no torrent

Usenet downloads, unpacked copies and other files in the watched shares have no ratio. They stay for the number of days set under **Days to keep other files**, 14 by default, and are then free to move.

The days count from the later of a file's modified time and changed time. An unpacked file often carries a modified time from years ago, while its changed time shows when it really arrived on the pool.

Symbolic links follow the same rule. Mover Tuning moves them, as links, since its version 2026.12.29. If you want links to stay on the pool, turn on its **Ignore symbolic links** filter.

### Your own ignore list

If you already keep an ignore list for Mover Tuning, enter its path under **Your own ignore list**. Seed Mover adds your lines to every list it writes, and what they cover stays on the pool even when a torrent is finished. A useful entry is the folder where your usenet client keeps unfinished downloads.

Keep the entries narrow. A line that covers your whole download folder, or the whole share, keeps everything in it from ever moving.

### Mover Tuning's thresholds

Seed Mover decides what **may** move. Whether anything **does** move is up to Mover Tuning. Its moving threshold sets how full the pool has to be before a run moves anything, and its freeing threshold sets how far a run empties it. If your moving threshold is 60% and the pool is 45% full, finished torrents stay where they are, and that is what you asked Mover Tuning for.

Seed Mover checks the moving threshold too. Below it, no torrent is stopped, because nothing is going to move.

### Stopping and starting torrents

Mover Tuning skips files that are in use, and a seeding torrent can keep its files in use. At or above the threshold, Seed Mover therefore stops the finished torrents that are about to move. What happens after the run depends on how far the torrent got:

- **All its files moved:** it stays stopped, as it has done its seeding. You can choose to have it started again instead, and it then seeds from the array.
- **Some files are still on the pool:** it starts again and gets another chance on the next run.

Torrents that were already stopped are left alone. If a run is cut short, or the client can't be reached afterward, the next run starts the torrents that still need it.

A moved torrent isn't broken. Its files keep the same path under `/mnt/user`, so the client still finds them, as long as its container is mapped to `/mnt/user/...` and not to the pool itself.

## What has been tested

Seed Mover is young, so here is exactly where it stands:

| Client | Testing so far |
| --- | --- |
| qBittorrent 4.6.3 | Tested end to end with Mover Tuning 2026.12.26 and 2026.12.29: real transfers, Mover Tuning's real script and files that really moved |
| qBittorrent 5.3.1 | A first real run on an Unraid server, with Mover Tuning 2026.12.26, was reported successful |
| Transmission | Only against a simulated server |
| Deluge | Only against a simulated server |
| rTorrent | Not supported |

Whichever client you use, read [Preview](#reading-preview) before you let the first run happen, and look at the result afterward.

## Requirements

- Unraid 6.12 or newer.
- The Mover Tuning plugin, installed and with its settings saved at least once.
- qBittorrent, Transmission or Deluge, with a web interface that the Unraid server can reach.
- Watched shares that move from a pool to other storage. In the share's settings, the mover action has to be Primary to Secondary.

## Installation

In Unraid, open **Plugins**, then **Install Plugin**, enter this address and install:

```
https://raw.githubusercontent.com/nathan1x/seed-mover/main/seed.mover.plg
```

Installing changes nothing about your moves yet. Seed Mover takes part once Mover Tuning is told to use it.

## Setup

If you now protect your torrents with an age rule in Mover Tuning, leave it on until the last step.

### 1. Tell Seed Mover about your shares and client

Open **Settings**, **Scheduler**, **Seed Mover**.

1. Under **Shares to watch**, enter the share you download to, and your media share if downloads are hardlinked into it. For example: `data` or `downloads, media`.
2. Set the ratio and the days seeded that make a torrent finished.
3. Fill in the **Path mapping** if your client runs in a container. The client reports paths as it sees them inside the container, and Seed Mover needs to know where those are on Unraid. If the container's settings map `/data` to `/mnt/user/data`, enter `/data=/mnt/user/data`. Separate several mappings with commas.
4. Enter your client's address and login. qBittorrent 5.2 and newer can use an API key in place of the user name and password.
5. Press **Save**.

Logins are stored as plain text on the Unraid flash drive.

### 2. Connect Mover Tuning

Open **Mover Tuning** on the same Scheduler page. Set **Show advanced settings** and **Show advanced filters** to Yes to see every option, then enter:

| Mover Tuning setting | Value |
| --- | --- |
| Script to run before mover | `/usr/local/emhttp/plugins/seed.mover/before.sh` |
| Script to run after mover | `/usr/local/emhttp/plugins/seed.mover/after.sh` |
| Ignore files and folders listed inside of a text file | Yes |
| File list path | `/boot/config/plugins/seed.mover/hold.txt` |

If you had your own list under **File list path**, enter its path in Seed Mover under **Your own ignore list** instead. If a watched share overrides Mover Tuning's settings, check its ignore list there too, where the option is called **Skip files listed in text file**.

### 3. Turn off what skips the list

These functions move files without looking at the ignore list, so they would move torrents that still have to seed.

| Where | What to do |
| --- | --- |
| Mover Tuning: Move All from Primary->Secondary shares when disk is above a certain percentage | Set to No |
| Mover Tuning: Force move of all files on a schedule | Set to No |
| Mover Tuning: Move Now button follows plug-in filters | Set to Yes |
| Unraid's Mover Settings: Mover schedule (7.2.1 and newer) | Set to Disabled, and use the Mover Tuning schedule instead |
| Unraid's own Move buttons, on the Main page and in Mover Settings (7.2.1 and newer) | Don't use them. Use Move now in Mover Tuning |

The last two come from a change in Unraid 7.2.1. Since then, Unraid's built-in mover runs separately from Mover Tuning and knows nothing of its filters.

### 4. Check Preview, then turn off the age rule

Press **Preview** on the Seed Mover page. It shows what a run would do with your saved settings, and changes nothing. Work through any line that starts with `SET UP`, save, and press Preview again.

When the torrents are listed as you expect, turn off **Move files based on age** in Mover Tuning. While it is on, a finished torrent still waits until its files are that old, which is the very wait Seed Mover is there to end.

From here on, everything happens on the Mover Tuning schedule.

## Reading Preview

Preview lists every torrent that has files on a pool:

```
VERDICT     RATIO     SEEDED  TORRENT (only those with files on a pool)
move         1.32      3.4 d  example-linux-24.04.iso
hold         0.41      2.0 d  example-bsd-14.iso
```

| Verdict | Meaning |
| --- | --- |
| `move` | Finished, and free to move |
| `hold` | Not finished: it still has to seed, is still downloading, or is being checked |
| `shared` | Finished, but another torrent that still has to seed uses the same files |
| `own list` | Finished, but a line in your own ignore list keeps files of it on the pool |

Around the list, Preview also shows:

- the version of Seed Mover that is running
- `SET UP` lines for settings that are missing or that would work against you, in Seed Mover, Mover Tuning or Unraid
- every line of your own ignore list, and whether it matches anything
- how many files are free to move and how many are held, with their sizes
- a line that starts with `Now:` when a pool is below Mover Tuning's moving threshold, so that nothing would move at the moment

If Seed Mover can't work out a safe answer, Preview says `Nothing would move:` and gives the reason. A run would come to the same conclusion.

## Settings

### When a torrent may move

| Setting | Default | What it does |
| --- | --- | --- |
| Shares to watch | empty | The shares Seed Mover looks after, separated by commas |
| Ratio reached | `1.00` | The ratio at which a torrent is finished. `0` ignores the ratio |
| Or days seeded | `14` | The seeding time at which a torrent is finished. `0` ignores it. Only one of the two can be `0` |
| Needs | Either one | Whether one of the two is enough, or both are needed |
| Days to keep other files | `14` | How long files that belong to no torrent stay. `0` lets them move at once |
| Stop finished torrents while they move | Yes | With No, torrents keep running, and Mover Tuning may skip their files as in use |
| Once a torrent has moved | Keep it stopped | Or start it again. This is only about torrents that Seed Mover stopped |
| Your own ignore list | empty | The full path of a list whose lines should be kept |
| Path mapping | empty | The container path = the path on Unraid |

### Torrent clients

Leave the address empty for a client you don't use. You can use several clients at once, and then all of them have to answer before anything moves.

| Client | Address, for example | Login |
| --- | --- | --- |
| qBittorrent | `http://192.168.1.10:8080` | An API key, or a user name and password |
| Transmission | `http://192.168.1.10:9091` | A user name and password, if it asks for them |
| Deluge | `http://192.168.1.10:8112` | The password of its web interface |

## Troubleshooting

Start with Preview, which names most problems itself. For a run that already happened, look in Mover Tuning's log and in Unraid's system log, where Seed Mover's lines carry the name `seed.mover`.

### qBittorrent doesn't accept the API key, or answers 403

The key was probably copied while it was hidden. qBittorrent then shows dots in place of most of it, and selecting the text copies the dots. Use the copy button beside the key. A real key starts with `qbt_` and has 32 characters.

If you use a password and Preview says that qBittorrent has blocked the server, it has seen too many wrong logins. Correct the login, then restart qBittorrent or wait.

### Preview says that no path mapping covers a folder, or that none of the files exist

The path mapping is missing or wrong. Preview names the folder the client reported. Find it among the container's path settings and enter it as the container path, then `=`, then the path on Unraid. All mappings have to be right before anything moves, because a wrong one would leave its torrents unprotected.

### A finished torrent stays on the pool

Check these, in this order:

1. Preview shows a `Now:` line. The pool is below Mover Tuning's moving threshold, so nothing moves yet.
2. Preview says `shared` or `own list` for the torrent. See [Reading Preview](#reading-preview).
3. Mover Tuning's age rule is still on. The torrent then waits for that as well.
4. Mover Tuning's log says that the files are in use. Check that **Stop finished torrents while they move** is set to Yes, and that no other program, such as a media server, has them open.
5. Mover Tuning reached its freeing threshold and ended the run before it got to this torrent.

### Mover Tuning's Test Mode reports files as in use

That is expected. Test Mode moves nothing, so Seed Mover doesn't stop any torrents for it, and the files of running torrents can still be open. In a real run they are stopped first.

### Nothing ever moves from a share

Look at your own ignore list in Preview. A line for the whole share or the whole download folder holds everything in it. Seed Mover adds its own lines by itself, so your list only needs what you want to keep on the pool for good.

### Torrents disappear from the client after a move

Seed Mover never removes torrents, but Sonarr and Radarr can. With **Remove Completed** on for the download client, Sonarr removes a torrent it has imported, together with its downloaded files, once the torrent is stopped and has reached the seeding limit that applies to it in qBittorrent. Seed Mover stops finished torrents, so it can complete that condition.

This may be just what you want, as a file hardlinked or copied into your library stays there. To keep the torrents, turn off **Remove Completed** for that client, or set **Once a torrent has moved** to start them again. With that second option they are still stopped during the run, so turning off **Remove Completed** is the sure way.

### Preview shows two installed plugins, or an old version

Unraid tells plugins apart by file name. If you install from a downloaded file that your browser renamed, such as `seed.mover (1).plg`, Unraid registers a second plugin. Remove every Seed Mover entry on the Plugins page, then install once from the address above. Your settings stay.

## Updating and removing

New versions arrive through Unraid itself. Open **Plugins** and press **Check for Updates**; when there is a newer Seed Mover, Unraid offers it there like for any other plugin. An update replaces the plugin's code and keeps your settings, so there is no need to remove the old version first.

When you remove Seed Mover, its settings and `hold.txt` stay on the flash drive, and `hold.txt` still holds the watched shares, so your torrents don't all move at once. To go back to Mover Tuning alone, open its settings, take out the two scripts and the ignore list, and turn your age rule back on.

## Development

| Path | What it is |
| --- | --- |
| `src/engine.php` | The decisions: the rules, the list, stopping and starting, and Preview |
| `src/clients.php` | Talks to qBittorrent, Transmission and Deluge |
| `src/SeedMover.page`, `src/save.php`, `src/preview.php` | The settings page |
| `src/before.sh`, `src/after.sh` | What Mover Tuning calls |
| `src/default.cfg` | The default settings |
| `build.sh` | Packs `src/` into the plugin file |
| `seed.mover.plg` | The built plugin, which holds every file itself |

Build with a version of your choice, or leave it out to use today's date:

```bash
./build.sh 2026.12.27p
```

There are three sets of tests:

- `tests/unit.sh` checks the rules, the failures and the calls to all three clients against a simulated server. It needs PHP with curl, and jq.
- `tests/install.sh` installs, updates and removes the built plugin in a private namespace. It needs root and PHP.
- `tests/e2e.sh` seeds real torrents with qBittorrent and moves them with Mover Tuning's real script. It needs root, several tools named at the top of the file, and a copy of Mover Tuning's source, which is not included here.

## License

Seed Mover is released under the [MIT License](LICENSE). You may use, change and share it, as long as the copyright notice stays with it.
