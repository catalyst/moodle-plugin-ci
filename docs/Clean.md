---
layout: page
title: Cleaning a plugin
---

The `clean` command deletes files that are only useful for developing a plugin, such as its version control and CI configuration, so they are not in a release of it. It does not need a Moodle install, a `version.php` or Composer.

```bash
moodle-plugin-ci clean plugin
```

The command modifies the plugin directory in place. Run it on a copy of the plugin, e.g. one prepared for the release, not on your working copy.

## What is deleted

By default these paths in the plugin are deleted:

* `.git`
* `.github`
* `.gitlab-ci.yml`
* `.gitignore`
* `.gitattributes`
* `.travis.yml`

Everything else stays, including `README.md`, `tests/` and `vendor/`.

To say what to delete instead, give `--delete` (or `-d`) as many times as needed. These replace the default list, so they are everything that is deleted:

```bash
moodle-plugin-ci clean plugin --delete .github --delete docs --delete 'tests/fixtures/*.json'
```

Paths are relative to the plugin, and may use the wildcards `*` and `?`. A path that does not exist is skipped, so the command can be run again.

## Safety

Nothing outside of the plugin is ever deleted. A path must be inside the plugin, without `.` or `..` parts, and a link inside the plugin is deleted instead of what it points to. A path that could lead out of the plugin stops the command with an error, before anything is deleted for it.

## Example

Prepare a release of a plugin that is built from its `composer.json`, see [Composer builds](ComposerBuild.md):

```bash
cp -r plugin release
moodle-plugin-ci clean release
moodle-plugin-ci composer-build release
```
