<p align="center">
  <img src="branding/templatelogo.png" alt="Template Deck" width="520">
</p>

<p align="center">
  <b>Every change to your Docker templates, kept, for unRAID.</b><br>
  What changed, when, and from what to what: and a way back to any version.
</p>

<p align="center">
  <img alt="Community Applications" src="https://img.shields.io/badge/Community%20Applications-pending%20review-d45e0b">
  <img alt="unRAID 7.0+" src="https://img.shields.io/badge/unRAID-7.0%2B-f15a2c">
  <img alt="Every change recorded" src="https://img.shields.io/badge/history-every%20change-2ea043">
  <img alt="Changes nothing until you click" src="https://img.shields.io/badge/changes-only%20when%20you%20click-555">
  <img alt="License MIT" src="https://img.shields.io/badge/license-MIT-blue">
</p>

<p align="center">
  <a href="https://www.buymeacoffee.com/hernandito" target="_blank"><img src="https://cdn.buymeacoffee.com/buttons/v2/default-yellow.png" alt="Buy Me a Coffee" width="122" height="34"></a>
</p>

---

<p align="center">
  <img src="screenshots/td-main.png" alt="Template Deck: the containers at a glance, the Appdata Backup summary, and one container's history with what changed on each day" width="900">
</p>

## What it is

When you click Apply on a container's edit page, unRAID saves its settings (its *template*) and forgets what was there before. Template Deck keeps every version: which port, path or variable changed, when, and from what to what. You can look at any version, compare two, download one, or put an old one back. It also keeps a record of **every app you installed and removed**, so months later you can still see what you tried, when, and how it was set up. And it shows your containers at a glance, how last night's Appdata Backup went, and what in your templates and appdata needs attention.

It lives under **Settings → Utilities → Template Deck**.

> **History starts when Template Deck is installed.** On its first run it fills in what it can find on your server: every Appdata Backup set (each holds a copy of all your templates) and the snapshots of the old *Docker Reports* user script. Versions older than those can't be recovered, so the sooner it is installed, the more it can help.

## Features

### The history
- **All changes**, or one container's own history, newest first, as a timeline with a band for each day.
- Each change shows the setting and its old and new value. Hidden values (passwords, API keys) only say that they changed.
- Saves are caught within seconds. **Autostart** and **auto-update** being turned on or off, and containers being **installed** or **removed**, are recorded too. Opening the page runs a fresh check.
- A **date strip** with only the days that have changes (hover one to see which containers), and a **year selector** once the history spans more than a year.
- **Search** in All changes finds every change of an app by name, including apps no longer in the lists.
- **Containers on this day**: which containers existed that day, and whether they were running. Days before installation are filled in from Appdata Backup logs and Docker Reports snapshots.
- **Also changed this day**: in one container's history, what else changed the same day.
- Every app shows its own icon, also apps no longer installed: it is downloaded once from the address in the template and kept.

### Apps you installed and removed
- **Every container you install or remove is recorded**, with the day, and so is every template added to or deleted from Add Container's list.
- **Removed apps keep their history**: open one (turn off *Hide deleted*) to see when it was installed, how it was set up, when it was removed, and download or reinstall its template.
- **Templates with no container**: the templates still in Add Container's list for apps you no longer run, with when each last ran (see Template check below).
- **Containers on this day** answers "what was I running back then?" for any day in the history.

### Any version
- **View this version**: the whole template, laid out like unRAID's edit page.
- **Compare**: any two versions side by side, differences highlighted.
- **Download .xml**: the template exactly as it was.
- **Restore this version**: today's template is saved first, the old one is put back, and unRAID's edit page opens so *you* click Apply. Nothing restarts until you do. Every restore is recorded and has an **Undo restore** button.

### Your containers at a glance
- Big numbers at the top: how many are **running**, **stopped**, **should be running** (stopped, but set to start automatically; shown only when there are any) and **unhealthy**, and when the last template change was.
- **All containers** opens every container's icon: grey when stopped on purpose, a dashed amber ring when it should be running, a red ring with **!** when it runs but doesn't work.
- **Unhealthy** means one of: its own health check fails, it keeps restarting, or its WebUI doesn't answer (checked twice in a row). Template Deck only looks; it never restarts anything by itself.
- **Updates**: a container with a newer image ready has an orange arrow on its icon, and the count shows beside the others. This comes from unRAID's own update check, so it matches the Docker page. Its popup then has an **Update** button, which asks first and runs unRAID's own update in its usual window.
- Click an icon (or **Actions** in a container's history) for **Start / Stop / Restart**, **WebUI**, **Logs**, **Console**, **Edit**, **History** and **Remove**. These use unRAID's own actions and windows, exactly like the Docker page.

### Appdata Backup at a glance
If you use the Appdata Backup plugin, a strip above the history shows how last night went, with one square per backup set still kept: the last good backup, how long it took, its size, the apps it saved (and whether the flash drive was included), the apps it skipped, and what the backup drive keeps. When a night fails, it says why in plain words (for example *the backup drive wasn't mounted*). **Details** shows the biggest apps, every set on the backup drive and the last run's log. Template Deck only reads Appdata Backup's files; it never changes its settings or backups. Without Appdata Backup, the strip doesn't appear.

<p align="center">
  <img src="screenshots/td-abstatus.png" alt="Appdata Backup details: the biggest apps in the newest set, every set on the backup drive with its result and size, and the last run's log" width="700">
  <br><sub>Appdata Backup details</sub>
</p>

### Template check
Collapsed under the history until you open it:
- **Problems in your templates** (shown only when there are any): a host port used by two containers (unRAID doesn't warn about this), and folders a container maps that don't exist (**Restart** recreates a missing folder: Docker creates it, empty, as the container starts).
- **Templates with no container**: pick one to see what it was, when it last ran and whether its folder is still there. **Archive** takes it out of Add Container's list (Template Deck keeps it, with its icon), **Restore** puts it back, **Reinstall** opens unRAID's Add Container page with it filled in, and **Delete template** deletes it for good.
- **Cleanup Appdata**: folders in appdata that no container, plugin or script points at. Folders that a plugin or User Script uses, git repositories, and folders you marked keep (here or in Appdata Cleanup Plus) are never listed. Deleting asks first, shows what is inside, refuses while something still uses the folder, and can't be undone.

<p align="center">
  <img src="screenshots/td-check.png" alt="Template check: a template with no container, with Archive, Reinstall, View, Download and Delete template, and an appdata folder left by a removed app, with Keep it and Delete" width="800">
  <br><sub>Template check</sub>
</p>

### Removed apps stay out of the way
Deleting a template (in Template check, or from a removed container's history) takes the app out of every list in Template Deck. Its history stays in All changes, with the deletion logged, and search finds it there. An app whose template is already gone can be taken out of the lists the same way (**Remove from list**). Installing the app again brings it back.

### Options
The gear beside the title opens **Options**:
- **Keep history for**: forever (the default), or 1, 2 or 5 years. Older changes are removed once a day; each template's newest version always stays.
- **Appdata Backup strip**: show or hide it.
- **Template Deck button on the Docker page**: a button after Add Container on unRAID's Docker page that opens Template Deck (on by default). Nothing else on that page is changed.

### Light and careful
- A small check every 5 minutes, and a watcher on the templates folder. Nothing heavy runs at night, and nothing is loaded from the internet to draw the page.
- The history is one SQLite file in `appdata/template.deck`. A template is a few KB and is only stored when something that matters changes, so years of history take a few megabytes.
- Template Deck changes something **only** when you click it, after a confirmation where it can't be undone: **Restore**, **Undo restore**, **Archive**, **Reinstall** and **Delete template** write to the templates folder on the flash drive; **Start / Stop / Restart / Remove** use unRAID's own container actions; **Delete** in Cleanup Appdata removes that one folder.
- Removing the plugin leaves the history in appdata, so reinstalling picks up where it left off.

## Install

> **Community Applications: pending review.** Template Deck has been submitted to Community Applications and is waiting for approval. Until it is listed in **Apps**, install it by URL as below; it updates the same way either way.

In **Plugins → Install Plugin**, paste:

```
https://raw.githubusercontent.com/hernandito/Template.Deck/main/template.deck.plg
```

Then open **Settings → Utilities → Template Deck**. Requires unRAID 7.0 or later.

## Credits

The **🞺** symbol beside All changes is one glyph of [Noto Sans Symbols 2](https://github.com/notofonts/symbols), bundled with the plugin under the SIL Open Font License 1.1 (see `tdk-symbol-OFL.txt`).

Template Deck is released under the MIT licence (see [LICENSE](LICENSE)).

## Support

- **Questions and help:** the [Template Deck support thread](https://forums.unraid.net/topic/201666-plugin-template-deck-every-change-to-your-docker-templates-kept/) on the unRAID forums.
- **Bug reports and requests:** [GitHub issues](https://github.com/hernandito/Template.Deck/issues).
