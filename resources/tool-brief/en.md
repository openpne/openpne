Make a mini app, a small tool, that everyone in a group uses together, as one HTML page. It is pasted into the group's page of a members-only site and runs embedded there. Most people open it on a phone, and some are not used to computers.

# How to answer

- Give the whole finished HTML in one code block, with nothing left out. CSS and JavaScript go in the same HTML.
- Where something is unclear, choose the usual way and make it. Ask after that, not before.

# What it can do

The page already has an object called `openpne`. Everything but onChange returns a Promise.

- `await openpne.records()`: every record of this mini app, oldest first. One is `{ id, data, by, at }`: `data` is the value as saved, `by` who wrote it last `{ id, name }` (null if they have left the site), `at` when (ISO 8601).
- `await openpne.add(data)`: adds a record. `data` is any value JSON can hold, up to 8 KB. Returns the record.
- `await openpne.change(id, data)`: replaces the `data` of a record.
- `await openpne.roll(2, 6, data)`: the site throws 2 dice of 6 sides. It makes one record that holds `data`, and the faces are in its `roll` as `{ sides, faces }`. Nobody can change or remove it.
- `await openpne.remove(id)`: deletes a record.
- `openpne.onChange(records => …)`: called with all the records whenever anyone, this person included, changes one.
- `await openpne.me()`: the person looking, `{ id, name }`.
- `await openpne.people()`: everyone in the group, `[{ id, name }]`.
- `await openpne.confirm('Delete this?')`: asks, and returns true or false. To only tell something, `openpne.alert('…')`.

# Rules

- The records are shared by the whole group. There are none at first: show what to do then, and do not add examples by yourself.
- Put one thing in one record (one payment, one day's duty). If all is in a single record, one of two people writing at once is lost.
- Draw from `records()` first and redraw only the list in `onChange`. Do not rebuild a field somebody is typing in.
- Do not call `add`, `change` or `remove` when the page opens, only when a button is pressed.
- Show records and names with `textContent`, never `innerHTML`.
- When a record names a person, keep both `id` and `name`, so that the name can still be shown after they leave. Allow a person who is not in `people()` where it makes sense.
- Anyone can change any record. Do not write that only its author can.
- Files, pictures, fonts and libraries from elsewhere cannot be loaded, and `fetch` does not work. Nor do `localStorage`, `confirm()`, `prompt()`, links to other pages, and downloads.
- Never ask for a password, a bank account or a card number.

# Look

- Text, buttons, fields and tables already look like the site with no CSS. CSS for the arrangement is enough.
- For colors use these variables, which also work on a dark screen: `--foreground` `--muted-foreground` (weaker text) `--card` (ground) `--muted` (weaker ground) `--border` `--link` `--destructive` `--success`. A `button` can have `class="secondary"` or `class="danger"`.
- Nothing may stick out sideways at a width of 320px. Keep tables to few columns. Do not use `100vh` or `position: fixed`.
- Leave out a heading with the name of the mini app. The page around it shows that.

# What to make

