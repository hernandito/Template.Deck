<p align="center">
  <img src="branding/templateicon.png" alt="Template Deck" width="128">
</p>

<h1 align="center">Template Deck</h1>

<p align="center">
  Every change to your Docker templates, and how last night's appdata backup went.<br>
  An unRAID plugin by hernandito.
</p>

<p align="center">
  <img alt="unRAID 7.0+" src="https://img.shields.io/badge/unRAID-7.0%2B-orange">
  <img alt="License: MIT" src="https://img.shields.io/badge/license-MIT-blue">
  <img alt="Community Applications: pending" src="https://img.shields.io/badge/Community%20Applications-pending-lightgrey">
</p>

## What it is
When you click Apply on a container's edit page, unRAID saves its settings (its *template*) and forgets what was there before. Template Deck keeps every version: which port, path or variable changed, when, and from what to what. You can look at any version, compare two, download one, or put an old one back.

It lives under **Settings → Utilities → Template Deck**.

> **History starts when Template Deck is installed.** On its first run it fills in what it can find on your server: every Appdata Backup set (each one holds a copy of all your templates) and the snapshots of the old *Docker Reports* user script. Versions older than those can't be recovered, so the sooner it is installed, the more it can help.

## Features

### The history
- **All changes**, or one container's own history, newest first, as a timeline. **Search** in All changes finds every change of an app by name, including apps no longer in the lists.
- Each change shows the setting and its old and new value. Hidden values (passwords, API keys) only say that they changed.
- Saves are caught within seconds. **Autostart** and **auto-update** being turned on or off, and containers being **installed** or **removed**, are recorded too.
- A **date strip** shows only the days with changes (hover one to see which containers), with a **year selector** once the history spans more than a year.
- **Containers on this day**: which containers existed that day, and whether they were running. Days before installation are filled in from Appdata Backup logs and Docker Reports snapshots.
- Templates with no container show their own icon too: it is downloaded once from the address in the template and kept.
- **Also changed this day**: in one container's history, what else changed the same day.

### Any version
- **View this version**: the whole template, laid out like unRAID's edit page.
- **Compare**: any two versions side by side, differences highlighted.
- **Download .xml**: the template exactly as it was.
- **Restore this version**: today's template is saved first, the old one is put back, and unRAID's edit page opens so *you* click Apply. Nothing restarts until you do. Every restore is recorded and has an **Undo restore** button.

### Your containers at a glance
- Big numbers at the top: how many are **running**, **stopped**, **should be running** (stopped, but set to start automatically; shown only when there are any) and **unhealthy**, and when the last template change was. Opening or reloading the page runs a fresh check.
- **All containers** opens every container's icon, alphabetically: grey when stopped on purpose, an amber ring when it should be running, a red ring when it runs but doesn't work.
- **Not healthy** means one of: its own health check fails, it keeps restarting, or its WebUI doesn't answer (checked twice in a row). Template Deck only looks; it never restarts anything by itself.
- Click an icon (or **Actions** in a container's history) for **Start / Stop / Restart**, **WebUI**, **Logs**, **Console**, **Edit**, **History** and **Remove**. These use unRAID's own actions and windows, exactly like the Docker page.

### Template check
Collapsed under the history until you open it:
- **Problems in your templates**: a host port used by two containers (unRAID doesn't warn about this), and folders a container maps that don't exist.
- **Templates with no container**: pick one to see what it was, when it last ran and whether its folder is still there. **Archive** takes it out of Add Container's list (Template Deck keeps it, with its icon); **Restore** puts it back; **Reinstall** opens unRAID's Add Container page with it filled in; **Delete template** deletes it for good.
- **Deleting a template** (here, or from a removed container's history) takes the app out of every list in Template Deck. Its history stays in All changes, with the deletion logged, and search finds it there. An app whose template is already gone can be taken out of the list the same way (**Remove from list**). Installing the app again brings it back.
- **Cleanup Appdata**: folders in appdata that no container, plugin or script points at. Folders that a plugin or User Script uses, git repositories, and folders you marked keep (here or in Appdata Cleanup Plus) are never listed. Deleting asks first, shows what is inside, and can't be undone.

### Appdata backup at a glance
If you use the Appdata Backup plugin, one line above the history shows how last night went, with one square per backup set still kept. When a night fails, it says why in plain words (for example *the backup drive wasn't mounted*). **Details** shows the biggest apps, the sets on the backup drive and the last run's log. Template Deck only reads Appdata Backup's files; it never changes its settings or backups.

## Light and careful
- A small check every 5 minutes, and a watcher on the templates folder. Nothing heavy runs at night.
- The history is one SQLite file in `appdata/template.deck`. A template is a few KB and is only stored when something that matters changes, so years of history take a few megabytes.
- Template Deck changes something **only** when you click it, after a confirmation where it can't be undone: **Restore**, **Undo restore**, **Archive** and **Reinstall** write to the templates folder on the flash drive; **Start / Stop / Restart / Remove** use unRAID's own container actions; **Delete** in Cleanup Appdata removes that one folder.
- Removing the plugin leaves the history in appdata, so reinstalling picks up where it left off.

## Install
Until it is listed in Community Applications: **Plugins → Install Plugin**, paste

```
https://raw.githubusercontent.com/hernandito/Template.Deck/main/template.deck.plg
```

and click **Install**. Then open **Settings → Utilities → Template Deck**.

## Support
Questions, ideas and bug reports: open an issue here on GitHub.

## License
MIT. See [LICENSE](LICENSE).
