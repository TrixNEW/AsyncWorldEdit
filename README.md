# AsyncWorldEdit

World editing for **Quark 6 / PHP 8.4**. Edits run on the main thread in chunk order within a per-tick time budget, through Quark's ordinary `setBlockAt()` so lighting, tiles, neighbour updates and clients stay in sync. Schematic files are read and written by worker threads. Nothing is scheduled while idle.

## Permissions

Permissions default to operators. Each subcommand checks its own permission:

- `asyncworldedit.selection`
- `asyncworldedit.edit`
- `asyncworldedit.clipboard`
- `asyncworldedit.history`
- `asyncworldedit.schematic`
- `asyncworldedit.brush`

## Commands

Everything lives under `//we` (alias `//worldedit`); `//we` lists available commands by page (seven per page by default for players). Use `//we 2` for the next page. Each subcommand also has the familiar shortcut without `we`, such as `//set` or `//schem load`.

| Area | Subcommands |
| --- | --- |
| Selection | `wand`, `pos1 [x y z]`, `pos2 [x y z]`, `hpos1`, `hpos2`, `sel [cuboid\|ellipsoid\|cylinder\|clear]`, `outline`, `expand`, `contract`, `shift`, `size`, `count <mask>`, `distr` |
| Editing | `set`, `replace <mask> <pattern>`, `walls`, `faces`, `hollow`, `overlay`, `naturalize`, `smooth`, `move`, `stack`, `gmask [mask]`, `seed` |
| Generation | `sphere`, `hsphere`, `cyl`, `hcyl`, `cube`, `hcube`, `pyramid`, `hpyramid` |
| Clipboard | `copy`, `cut`, `paste [-a\|-o]`, `rotate <degrees>`, `flip <x\|y\|z>`, `clearclipboard` |
| History | `undo`, `redo`, `cancel`, `status` |
| Brushes | `brush sphere\|cylinder\|overlay <pattern> [radius]`, `brush smooth [radius]`, `brush clipboard`, `brush none`, `brush mask [mask]` (`//mask`), `brush range <blocks>` (`//range`) |
| Schematics | `schem load <file>`, `schem save <file>` |

```text
//we set 70%stone,30%dirt
//gmask #solid&!stone
//paste -a
//we brush sphere stone 3
//schem save house.mcstructure
```

Selections can be cuboids, ellipsoids or cylinders. Patterns support weights and `#existing`; masks support `#air`, `#solid`, `!`, `&`, `,` and parentheses. The global mask applies to the blocks being replaced, except for `move` and `stack`, where it selects which source blocks move.

Cuboid selections show a private wireframe around the outer block edges. Quark builds without primitive shapes use particles instead. Curved outlines mark exposed block faces. Use `//outline` to toggle the preview.

Clipboard pastes preserve the selection shape, including after rotations and flips. Schematic exports store the full bounding box. Look targeting for `hpos1`, `hpos2` and brushes uses block collision shapes, so the ray can pass through the empty half of a slab.

## Behaviour and limits

- Each player runs one operation at a time; operations in overlapping boxes are refused rather than interleaved. Undo and redo lock only the box they touch.
- **Chunks are prepared first.** Before an operation changes any block it loads, and if needed generates and populates, every chunk it covers, and holds them until it ends. If a chunk cannot be prepared (generation fails, `chunks.generate` is off, the chunk limit is hit, nothing progresses for `chunks.timeout-seconds`) the operation fails with no block written, so a schematic is never half pasted. Unloaded chunks are read from disk on the main thread, at most `chunks.starts-per-tick` per tick; generation runs on Quark's generator threads, at most `chunks.concurrency` chunks at a time across all players. `//we status` and periodic messages report chunk progress, then editing progress.
- Copy, cut, `count`, `distr` and undo/redo never generate terrain: they load chunks that exist and refuse ones that do not. Undo and redo prepare only the chunks that hold changes. Chunks the edit area only brushes (for example the corners of a sphere's box) are prepared too, because the box is reserved as a whole. Light and block updates at the edge of the prepared area follow Quark's normal rules for neighbours that are not loaded.
- Cancelling, disconnecting before the chunks are ready, or unloading the world releases the chunks and writes nothing; once blocks are being written a disconnect finishes the operation so it stays undoable as a whole.
- `config.toml` `[chunks]` turns loading and generation off, caps the chunks one operation may hold (`max-chunks`, default 1024) and sets the per-tick and concurrent limits. With both off, operations over unloaded chunks are refused as in earlier versions.
- Cancelling keeps applied changes undoable. History is held in memory, shared under one limit with the oldest steps evicted first, and ends on disconnect, world unload or restart.
- Sponge `.schem` v2/v3 imports accept states Quark resolves exactly. Bedrock `.mcstructure` imports and exports up to the clipboard block limit; an `asyncworldedit_origin` tag keeps the clipboard pivot.
- Quote schematic filenames that contain spaces. Load matches a name without its extension case-insensitively when exactly one `.schem` or `.mcstructure` in the schematics folder matches. Save adds `.mcstructure` to a bare name.
- Unsupported data fails explicitly: inventories and other item-bearing tiles, pistons, secondary block layers (waterlogging), legacy `.schematic`, entities, biomes, Java block entities and rotating block entities.
