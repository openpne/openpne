# The first screen

A Modern page is empty until its scripts have come, which on a slow phone takes longer than everything before it. For
some pages the document carries what a phone shows first, as HTML that Blade draws out of the same props
([`FirstScreen`](../../app/Support/FirstScreen.php)). React throws it away and draws the page as ever.

It has to stand where React's page then stands, to the pixel, or the page jumps under the reader's eyes.
[`first-screen.spec.ts`](../../tests/e2e/first-screen.spec.ts) holds the scripts back, records every text and picture in sight with its
place and look, and compares them with the page the scripts then draw.

## What it draws, and when it draws nothing

`FirstScreen::DRAWERS` names a class for each Inertia component. Its `draw()` returns null for whatever it cannot draw as React
will, and the page is then empty until the scripts come, as any other. A guest, an address with a query, a page with a notice above its content, and a site whose own HTML has a script, which may look for the page and write in it, get none.

The server is not told of a `#` in the address, nor that the page is read again or returned to, where the member's place in it comes back.
The document looks for those itself, and takes its first screen away.

The frame takes `$opensAt`: `top` for a page that starts at its beginning, `foot` for a conversation, and `cut` for one drawn without its upper rows.

A talk ([`TalkFirstScreen`](../../app/Features/GroupTalk/TalkFirstScreen.php)) opens at its foot, so its rows hang from the
composer, and what is left out can only be missing above them. A message whose height only React knows, such as one with a poll or a video,
is left out with all that is above it, and the place of those rows stays empty until React draws them. The card about what was missed is React's too.

A diary entry ([`DiaryFirstScreen`](../../app/Features/Diary/DiaryFirstScreen.php)) opens at its top, so what is left out can only be
missing below: the title, the author, the time and the text are drawn, and nothing after them. Its card is open at the foot, since React
goes on with it. A long text with cards, videos or polls between its lines is drawn down to the first of them.

- **A new kind of content above or within a diary's text goes in both.**
- **A new kind of content in a talk's row goes in both**, or in `isOfUnknownHeight()`.
- The class names in `resources/views/first-screen/` are those of the React components each file names. Change both together.
- The icons are Lucide's paths, in `icons.json`.
- It is below the `lg` breakpoint only. At desk width the scripts start at once.

## What a member can do with it

Links are links. What needs a script is drawn paler and cannot be pressed, and the composer has no field: what is typed into one
would be gone when React draws its own.

## The scripts wait for it

Scripts asked for with the document share a slow line with the stylesheet, which the first screen cannot be painted without. The
document holds their tags in a `<template>` and puts them in its head after the first paint, or at once in a tab in the background, which
is never painted.

A service worker's message that comes before the app listens is dropped by the browser, so a small script in the document
keeps them until [`notification-open.ts`](../../resources/js/lib/notification-open.ts) asks.
