# theme_fajr

Fajr Center look for Moodle 4.5 — a child theme of Boost (no Boost file is modified).

* Brand colours, fonts (Poppins + Tajawal, loaded from Google Fonts), pill buttons and soft cards from fajr.com.
* A split sign-in page: form on one side, brand panel on the other.
* A navy banner on course pages and a highlighted style for live classes (BigBlueButton).
* Shows the "Next live class" card on the dashboard and course page when `block_fajrnextclass` is installed.
* Administrators, managers and teachers always see the navigation menus: the theme adds the body class `fajr-staff`
  and keeps `.list-group` visible for it, even if a site-wide rule in Additional HTML hides every `.list-group`.
* Lesson buttons the team writes in course pages keep working: the classes from the old Adaptable custom CSS
  (`iLive`, `iQuiz`, `iAss`, `iPDF`, `iPDF1`, `iPP`, `iJPG`, `iChat`, `iForum`, `iChoice`, `iLecture`, `iLessons`,
  `iWorkshop`, `Label1`, `Label2`, `tContainer`, `newPic`) are restyled as 3D buttons with a soft glow in Fajr colours, with Font Awesome icons.
  A button that links to the chat (technical support) is green with a headset icon, narrower and centred.
  Yellow text in those buttons (an inline `color: #ffff00`, used for the final exam) is shown in a calm gold (`#f1dc9c`).
  On phones the live class takes a full line and the quiz and assignment sit side by side under it.
* The Fajr logo is used in the top bar unless a compact logo is set under Site administration > Appearance > Logos.

Preview without switching the site: enable "Allow theme changes on the URL" (Site administration > Appearance >
Themes > Theme settings) and open any page with `?theme=fajr`.
If the SCSS ever fails to compile, Moodle falls back to Boost's own CSS, so the site stays usable.
