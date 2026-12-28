# TransferIt: transfer.it links in Synology Download Station

A Download Station plugin for DSM 7. Paste a `https://transfer.it/t/…` link, and
your NAS downloads the file itself.

## The goal

[transfer.it](https://transfer.it) is MEGA's file transfer service. The link it gives
opens a web page, not a file, so Download Station alone saves the page. With this
plugin, Download Station gets what was sent:

- a transfer of one file arrives as that file, under its own name;
- a transfer of several files arrives as one `.zip`, named after the transfer.

No account is needed.

## The means

1. The plugin asks the transfer.it API what the link contains.
2. It picks the only file, or the archive the server prepares when there are several.
3. It asks for the storage address of the **decrypted** copy. Unlike MEGA, transfer.it
   is not end-to-end encrypted: it holds the keys and decrypts on the fly.
4. Download Station downloads that address like any other file.

## Installation

1. In Download Station, open **Settings › File Hosting** and click **Add**.
2. Choose `TransferIt(1.1.1).host`.

Transfer.it then appears in the list, enabled. To update the plugin, delete it from the
list first: Download Station refuses a plugin whose name is already installed.

## Usage

Paste the link as it is:

```text
https://transfer.it/t/XXXXXXXXXXXX
```

### Starting at once

A plain link takes about 90 seconds to start: Download Station first probes it with a
HEAD request, which transfer.it never answers, and calls the plugin only after three
timeouts. A plugin cannot turn this probe off, but there are two ways around it:

- tick **Show dialog to select files for download** when you add the link: the plugin
  then hands Download Station an address that answers at once;
- or add `.dl` after the identifier yourself, whatever the transfer contains:

```text
https://transfer.it/t/XXXXXXXXXXXX.dl
```

A plain link waits again each time a paused task is resumed; these two do not.

### Protected transfers

For a transfer protected by a password, add the password to the link:

```text
https://transfer.it/t/XXXXXXXXXXXX?pw=PASSWORD
```

Both can be combined: `https://transfer.it/t/XXXXXXXXXXXX.dl?pw=PASSWORD`.

Write special characters in URL form, for example `%26` for `&`. The password is
part of the link, so anyone who can see the task can read it. The plugin only sends
transfer.it a key derived from it, as the web page does.

### When a task fails

Download Station only has a fixed set of messages. Here is what they mean for a
transfer.it link:

| Message | Meaning |
| --- | --- |
| Broken Link | The link is wrong, or the transfer has been removed |
| File(s) not found | The transfer has expired, was taken down, is empty or has reached its access limit |
| Premium account required | The password is missing or wrong; no premium account is involved |
| Download requests have been sent too frequently | The archive is still being prepared, or transfer.it is busy or unreachable: try again later |

## Limits

- The files of a transfer cannot be picked one by one: you get the whole archive.
- The plugin relies on the API of the transfer.it web page, which is not documented and
  may change without notice.
- MEGA's terms of service apply to what you download.

This project is not affiliated with MEGA or Synology.

## Development

PHP with curl and openssl, and Python 3 to build the archive.

```bash
php tests/run.php                                    # offline tests
php try_link.php 'https://transfer.it/t/…' out.bin   # a real link, end to end
python3 build.py                                     # writes the .host archive
```

The version is set in `INFO` only; `build.py` names the archive after it.

## Credits

Adapted from [synologygofilehosting](https://github.com/antnardo/synologygofilehosting),
itself based on
[Gizmo091/synology_1fichier_hosting](https://github.com/Gizmo091/synology_1fichier_hosting).
[transferit-py](https://github.com/viperadnan-git/transferit-py) documents the
transfer.it API; no code was taken from it.

## License

MIT, see [LICENSE](LICENSE).
