# Calendar visibility and mobile navigation

These isolated fixtures load the application CSS. The [candidate run](https://github.com/Bassamalsaqqa/account/actions/runs/52713323916) used 105e0d29eff4311727d5a18cd9a112a053272b7f with Google Chrome 158.0.8127.88. The earlier sample used ee022031 with Chromium 159. The browsers differ, so the measurements describe each capture and cannot isolate the effect of CSS alone. Full application captures are available separately.

The focused date icon measured 1.98:1 before and 10.62:1 after, using the strongest icon pixel against its adjacent fill in standard contrast. Both writing directions, standard and increased contrast, and six states produce 24 entries per revision. The script also counts pixels reaching 3:1, records the native color scheme, and checks for a zero-width border and no shadow. The disabled state is recorded separately. These tests cover the native date affordance on this Chromium build. Forced colors and other browsers require separate assessment.

The hidden skip link was partly visible in 12 of 96 cases before and in zero cases after. The navigation check covers 320, 390 and 768 CSS pixels, Arabic and English labels, four combinations of available links, and root font sizes of 16, 20, 24 and 32 pixels. It checks label fit, 44-pixel minimum targets, visibility after focus and full sheet coverage. It uses fixed labels from the revised component. It does not simulate real assistive technology or a device keyboard.

After the [locked setup](../tools/README.md), run the following in a private copy of this directory and set CHROME_BIN to the sandboxed Chromium executable. Use a fresh output name.

```sh
node calendar-check.cjs /path/to/built-candidate repeat
node nav-check.cjs /path/to/built-candidate repeat
```
