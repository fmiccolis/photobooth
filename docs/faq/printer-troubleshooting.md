# Printer troubleshooting

## Dye-Sublimation Photo Printers and Linux

Informative read about Dye-Sublimation Photo Printers and Linux can be found at [Peachy Photos Blog](https://www.peachyphotos.com/blog/stories/dye-sublimation-photo-printers-and-linux/)

## Select a printer for an event

The **Printer** selection in the admin panel's **Printing** section lists the
configured CUPS queues on Linux (`lpstat -p`) and the installed printers and
printer connections on native Windows (PowerShell `Get-Printer`). The saved
selection remains available if discovery fails or the queue has been removed.

Under **Commands**, use the unquoted `{printer}` placeholder in the print command.
On Linux, for example:

```sh
lp -d {printer} -o landscape %s
```

For multiple copies (`max_multi` greater than 1), keep the copy placeholder first:

```sh
lp -d {printer} -o landscape -n %d %s
```

On Windows, the default command uses `{printer}` with `ImageView_PrintTo`.
For an existing custom Windows command, replace the fixed printer argument with
`{printer}` if you want to use the selector. Windows commands with `{printer}`
require a printer name without `"`, `%`, or `!` because PHP's Windows shell
escaping cannot preserve these characters.

Select the desired printer and save. The queue name is inserted as a shell-escaped
argument. Commands without `{printer}` continue to use their configured target.
A command containing `{printer}` requires a selection.

## Printing on Linux with USB Printers

If your printer is connected via **USB**, you’ll need local drivers for it to work.

In many cases, there may not be an official driver provided by the manufacturer.

### Gutenprint Drivers

The **OpenSource Gutenprint** project provides support for a wide range of printers and is often the best option when no vendor drivers are available.

- Project website: [Gutenprint](http://gimp-print.sourceforge.net/)
- Supported printers: Hundreds of models across multiple brands

**Recommendation:** Compile and install the latest Gutenprint driver from source to ensure your printer drivers are fully up to date.

### Building the Latest Gutenprint on Linux

A detailed guide for compiling the latest Gutenprint driver can be found here:
[Building Modern Gutenprint](https://www.peachyphotos.com/blog/stories/building-modern-gutenprint/)

---

## How to administer CUPS remotely using the web interface?

By default the CUPS webinterface can only be accessed via [http://localhost:631](http://localhost:631) from your local machine.

To remote access CUPS from other clients you need to run the following commands:

```
sudo cupsctl --remote-any
sudo /etc/init.d/cups restart
```

---

## Printing fails - Debugging
- Set the **log level to 2** in the admin panel.
- After printing shoes an error message, open the **debugpanel** and check the **Photobooth log**. The log usually shows why the error occurs (most often a wrong print command).

---


If printing fails, make sure a **default printer** is defined. You can check or set it using:

```
lpoptions
```

If needed, you can **specify the printer** directly in the print command:

```
lp -d <Printer_Name> <file_to_print>
```

or using `lpr`:

```
lpr -P <Printer_Name> <file_to_print>
```

### Make sure `www-data` user can print

Sometimes, the web server user (`www-data`) does not have permission to print. You can fix this by adding `www-data` to the `lp` or `lpadmin` group (depending on your system):

```
sudo usermod -aG lp,www-data
```

After that, you need to reboot once to apply.

**Tips:**

* Replace `<Printer_Name>` with the exact name of your printer (use `lpstat -p` to list printers).
* Ensure the printer is online and connected.
* For network printers, make sure the hostname or IP is correct.
* Replace `<file_to_print>` with `%s` if adding your print command to your Photobooth configuration.

---

## Enable the printer via CUPS

Enable the printer (optional, only needed if it was disabled, e.g. paper empty).
Via command line you can enable the printer as follows (adjust the printer name as needed).
```
cupsenable Canon_SELPHY_CP1300
```

Print with specific options (adjust printer name and options as needed, `%s` will be replaced by Photobooth, which is the fule to print):
```
lp -d Canon_SELPHY_CP1300 -o landscape -o fit-to-page %s
```

In some cases it might be useful to combine both commands, trying to activate the printer if needed and start the print job right after that:

```
cupsenable Canon_SELPHY_CP1300; lp -d Canon_SELPHY_CP1300 -o landscape -o fit-to-page %s
```

---

## Using systems default printer via Photobooth
If the printer is set as default and CUPS default settings should be used, Photobooth print command can look simple like this:
```
lp %s
```

---

## Multi-print
If multi-print is enabled, two arguments are required (copies + file). On Linux the Print command on Photobooth should look like this:
```
lp -n %d %s
```
or with own options defined:
```
lp -o landscape -o fit-to-page -n %d %s
```

**Notes**

- first argument = number of copies
- second argument = path and filename

---

## Show remaining prints

Enable **Show remaining prints** in the print settings to show a badge with the prints left on the start screen and on the result screen, so you see it even when guests take one photo after another without going back to the start screen.

On the start screen, choose the corner where the badge appears. Corners already used by the logo, the start screen text, the start screen QR code or the fork badge can't be selected; if the saved corner gets taken later, the badge moves to the nearest free one. On the result screen the badge is always shown at the top center, clear of the buttons.

Set **Warn when remaining prints reach** to the number of prints at which you want to be warned, for example `20`. From that number down the badge turns red, gets bigger and pulses, so you can spot it from a distance and change the media between guests. The warning only applies to print counts, not to ink or toner levels in percent. Set it to `0` to turn it off.

Photobooth doesn't talk to the printer itself: it asks the local CUPS server (`localhost:631`) for the supply levels the printer driver reported. So it works with any driver that reports them, whatever the brand:

- **Dye-sublimation printers with Gutenprint** (Canon SELPHY, DNP/Citizen, Kodak, Mitsubishi, Shinko/Sinfonia, Sony, HiTi, Magicard): the badge shows the number of prints left, already corrected by the driver for the specific model. Whether a model reports an exact count or only "media present" depends on the model.
- **Inkjet and laser printers** (driverless IPP Everywhere/AirPrint, HPLIP, vendor drivers): they report ink or toner in percent, so the badge shows the lowest level.
- **Printers whose driver reports nothing, and Windows:** use the manual counter below, otherwise the badge stays hidden.

The printer is taken from `-d` (`lp`) or `-P` (`lpr`) in your print command; without it the CUPS default printer is used.

Drivers update these values while printing and CUPS keeps them across restarts, so the badge shows the level reported by the last print job. After changing the media it updates with the next print.

### Limit copies to the prints left

When the media runs out in the middle of a job, dye-sub printers such as the DNP DS40 stop with a "ribbon end" or "paper end" error. The next job then makes the driver stop the whole CUPS queue: every print sent afterwards piles up until you load new media and press **Resume printer** in CUPS.

Enable **Limit copies to remaining prints** to avoid this:

- In the copies dialog the **+** button stops at the prints left, and the dialog says how many are left.
- With no prints left, the print button shows "The printer is waiting for new paper" and nothing is sent to CUPS. The same check runs on the server, so two guests printing at the same time can't both take the last prints.
- Printer drivers update the count while or after printing, not when the job is queued. Photobooth subtracts the copies it sent that the printer doesn't show yet.
- After loading new media press **Restart counter** under **Media replaced** in the print settings. The printer reports the new media only with the next job, so until then copies aren't limited and the badge shows `–`.

The last job uses exactly the prints left: while it prints you have time to fetch the new media. The limit needs a printer that reports a print count, or the manual counter below; it doesn't apply to ink or toner levels in percent. Prints made outside Photobooth aren't known in advance, so keep a few prints of margin if you also print from other computers.

#### Unlock printing by itself after loading new media

CUPS learns the prints left only while printing, so after loading new media it still reports 0 and printing stays blocked until you press **Restart counter**. Set **Command that reads the prints left from the printer** (advanced view) to let Photobooth ask the printer itself instead. For DNP printers with Gutenprint:

```
BACKEND=dnpds40 /usr/lib/cups/backend/gutenprint53+usb -s
```

The backend name depends on the Gutenprint version: check it with `ls /usr/lib/cups/backend/`. Photobooth runs the command only while printing is blocked, at most every 15 seconds, and only when CUPS is idle with no job queued, so it never disturbs a print. As soon as the printer reports new media, printing is unlocked and the badge shows the real count, without waiting for a job. The command may also be your own script that prints just the number of prints left.

Check that the web server user can talk to the printer before the event, with the printer connected and idle:

```
sudo -u www-data env BACKEND=dnpds40 /usr/lib/cups/backend/gutenprint53+usb -s
```

The answer must include a line like `Native Prints Remaining on Media: 357`. If it says the printer can't be opened, the `www-data` user has no access to the USB device: add it to the group that owns the device (often `lp`). Leave the field empty to turn it off: **Restart counter** keeps working in any case. Errors are written to the Photobooth log.

### Manual counter

If your printer doesn't report its supplies, set **Prints per media pack** (advanced view) to the number of prints your paper or ribbon pack holds, then press **Restart counter** under **Media replaced** every time you load new media. Photobooth counts the prints it sends and shows how many are left. The counter is also used when CUPS can't be reached, for example on Windows.

What the printer reports always wins over the manual counter. The counter only knows about prints sent by Photobooth: test prints, prints from other computers, failed prints and reprints of jammed sheets aren't counted, so treat it as an estimate. Set the value to `0` to turn it off.

### Check what your printer reports

Run this on the Photobooth machine (needs the `cups-ipp-utils` package) and replace `<Printer_Name>` with the name shown by `lpstat -p`:

```
ipptool -tv ipp://localhost/printers/<Printer_Name> get-printer-attributes.test | grep -i marker
```

- `marker-message` like `357 native prints remaining on 6x4 media`: the badge shows the print count.
- `marker-levels` between 0 and 100: the badge shows a percentage.
- No `marker-` lines, or only negative levels: your driver doesn't report supplies and the badge stays hidden.

---

## Special printer specific notes

### Canon Selphy CP1300/CP1500

- make sure using latest firmware on your Canon Selphy
