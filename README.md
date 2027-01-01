# ZoePHP
Unofficial PHP client for electric cars from Renault, Dacia and Alpine.

> **Private, unofficial project with no connection to Renault, Dacia or Alpine. Use it at your own risk.**

**Tested cars:** The script should work with electric cars from Renault, Dacia and Alpine, but I could only test it myself with a "Renault Zoe Ph1 (2018)" and a "Renault Megane E-Tech (2022)". If something does not work with your car, please open an issue and add the model.

The current version was developed with the help of AI (Anthropic Claude).

No web server? [ZoePHP for Android](https://github.com/db-EV/ZoePHP-Android) shows the same dashboard as an app.

## Requirements
* Electric car from Renault, Dacia or Alpine with active data subscription
* Webserver with PHP 8.0 (or newer) and cURL installed
* Write permissions for the script in its own folder. A cron job that starts the script directly ("php index.php cron") has to run as the same user as the web server.

## Usage instructions
* Copy the content of the folder "src" to your webserver and open it in a browser. There is no configuration file to edit.
* Sign in with your My Renault account. If Renault asks for a second step (two-factor authentication), you get a code by email. I could not test this myself, because Renault does not ask for it with my account yet. The password is only used for signing in and is not saved.
* Select the vehicles you want to see. The script then finds out what each of them can do and hides functions that are not available.
* Everything else (name, language, mails, CSV, ABRP, weather, intervals) can be changed at any time under "Settings".
* The script saves its data in the folder "data". It contains your login token, so don't publish it. In the settings you can choose another folder, for example outside of the web root. It has to be empty and writable, and the saved data is moved to it. If that folder should ever be lost, delete "data-path.php" to use the default folder again.
* When you activate "Save data (CSV)" the script saves all data records of the vehicle. You can export the file in the settings and import it into Microsoft Excel, for example. A file keeps its columns: to get new ones after an update, export and delete it. For saving your car's data regulary you can run the script periodically, for example with cron.
* If it wasn't possible to receive new data from Renault you will see a notice together with cached data.
* You can activate two simple mail notifications when running the script periodically: When 1) a specified battery level is reached and/or 2) charging is finished. You can even execute commands when these events are triggered. For security reasons they can only be set on the command line of the server: "php settings.php exec_bl 'bash hello.sh'" (battery level) or "php settings.php exec_csf 'bash hello.sh'" (charging finished).
* When the battery level above is reached you can also activate the schedule mode to stop charging. To prepare for this, you need to set a charging schedule in the car. Place it outside of your typical charging times. For example: If you don't usually charge at night, create a charging schedule for 04:00 to 04:30.
* When you call the script periodically using "index.php?cron" or "php index.php cron" you can set how often the Renault API is called (charging/not charging), regardless how often the script itself is called. All vehicles are updated.
* Commands can also be sent by other systems: "index.php?acnow", "?chargenow", "?cmon" and "?cmoff". They are sent to all vehicles. To address a single one, add the last 6 characters of its VIN: "index.php?acnow&vin=001234" or "php index.php acnow 001234". The settings show what to use for each vehicle: if two of your vehicles share the same ending, more characters are needed. "cron" works the same way. After a command the browser is redirected, so that reloading the page does not send it again. In cron mode ("index.php?cron&acnow") the output tells whether the command was accepted. The command is sent at once, the interval only applies to new data.
* Other programs can read the data as JSON: "index.php?json", or "index.php?json&vin=001234" for a single vehicle. The [Android app](https://github.com/db-EV/ZoePHP-Android) uses this to save requests to Renault. Like the page itself, it asks Renault for new data at most once per minute. The output contains the position of the car, so protect the script with a password.
* The intervals can be as short as one minute if the cron job runs every minute. Renault is said to allow only about 60 requests per hour, and each update takes one to four per vehicle. If Renault reports too many requests, the script does not ask for data for one hour. Commands are still sent.
* When you call the script periodically you can also submit live data to ABRP. Just add your ABRP generic token and car model in the settings. If ABRP refuses the data, the reason is shown on the dashboard.
* If your car reports its position, you can switch on the weather in the settings. It comes from [Open-Meteo.com](https://open-meteo.com/) without an API key and belongs to the place and time of the last position. For this, the position is sent to Open-Meteo, rounded to about one kilometre.
* For security reasons I recommend to secure the script with basic authentication or other access restrictions.

## Updating from a version with config.php
* The settings are not taken over. Start with an empty folder, open the script in a browser and set it up once.
* Delete the old files. "config.php" contains your password, and "session" is no longer needed. Keep "database.csv" if you want to use the old data records.
* If you use the old address again, your cron job works as soon as the setup is finished.

## Translations
The script is available in different languages. Following are already included:
* English
* Deutsch
* Español
* Français
* Italiano
* Svenska

## Screenshots
Renault Zoe | Renault MeganE
------------ | -------------
![Screenshot Renault Zoe](screenshot_ph1.png) | ![Screenshot Renault MeganE](screenshot_ph2.png)

## Credits
* Weather data by [Open-Meteo.com](https://open-meteo.com/) (CC BY 4.0)
* @ToKen for the original weather integration
* Two-factor authentication and endpoints: [renault-api](https://github.com/hacf-fr/renault-api) (MIT)
* [Muscat's OxBlog](https://muscatoxblog.blogspot.com/2019/07/delving-into-renaults-new-api.html) for decrypting the Renault API

Renault, Dacia, Alpine and the model names are trademarks of their owners. They are only used here to say which cars the script is for.
