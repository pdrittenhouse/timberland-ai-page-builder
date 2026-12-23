# Design references in a conversation

A conversation can hold up to four design references: a **Figma frame**, or an **image** used as a whole-page design, a section design, or an asset to place. They are added in the dashboard (the **Design references** panel above the messages) and stay with the conversation, so every later message is answered with them in view.

## What is kept

For each reference the conversation stores its identity (Figma file and frame; or the media-library attachment id), its scope, a label, and a **bounded summary** (at most 6,000 characters, 40 sections). It never stores a Figma token, an API key or image bytes. Removing a reference deletes its summary; the messages stay.

The history is text only. A reference is read **once**, when it is added, and later messages are given the summary, not the image and not a fresh Figma read. Figma is read again only when you press **Read it again from Figma**.

## What the model receives, and what it does not

| Reference | The model receives | Provenance |
|---|---|---|
| Figma frame | Text and structure extracted from the frame (names, sizes, copy). Not the Figma file, not pixels. | Measured |
| Image (page or section) | A model's reading of the image. The bytes are sent to your provider **once**, when added. | Interpreted, reduced fidelity |
| Image to place | Its attachment id, label (or title) and alt text, with each message. The image itself is never sent. | Media library |

Each reference shows this wording, and shows what was sent to the provider (Figma-derived text counts the messages that carried it). Every image reading is also written to a disclosure log in the conversation (time, attachment, size, and whether it succeeded or failed after being sent). It survives removing the reference. The one-off image reading is not in the usage tab: the image path does not report usage.

## Your brief

Your first message is kept unchanged as the brief (up to 16,000 bytes). If long conversations drop their oldest messages, the brief is repeated to the model so it is never lost. A reference never rewrites it. A conversation that started before briefs were kept has none: its first message can no longer be known, and the latest message is never mistaken for it.

## Figma sections and re-reading

A Figma reference used as a **section** must name one section of the frame; the panel asks, and only that section's text is kept. **Read it again from Figma** re-reads from the stored link, frame and section, keeps the reference's id, label and message count, and is the only thing that asks Figma again. It is rate limited like an image reading.

## Conflicts and explicit changes

- Only one whole-page reference is allowed. Adding a second is refused with a choice: **Replace it** or **Keep it and cancel**. Nothing is replaced silently.
- Replacing and removing are explicit buttons; removing asks for confirmation.
- A conversation that already created a draft takes no more reference changes.
- If the model sees two references that would lead to different treatments, it is told to say so rather than choose.

## Failures

No reference is stored when a read fails, but a failed image reading is still written to the disclosure log, because the image may have reached the provider. The messages are specific: no Figma token (400), a link that is not Figma (400), no access (403), rate limited (429), Figma or the provider unavailable (502), a link with several designs (the panel asks which), a frame with no page design (422). Provider keys are redacted from error text. Labels, frame names, titles and alt text from other people are reduced to one clean line before they reach the model, and alt text is passed as fenced data. References and the brief share a fixed byte budget, checked before any paid call.

## REST

`POST /taipb/v1/conversations/{uuid}/references` with `revision`, `action` (`add`, `replace`, `remove`, `refresh`) and, for add/replace, `kind` (`figma`/`image`), `scope` (`page`/`section`/`asset`), `label` (required for a section), `url` and optional `page`/`section`/`refresh` (Figma) or `attachment_id` (image). It needs the same gate as every conversation route, and reading an attachment requires permission to read it.

## Not built here

The block-editor panel manages references with the same panel as the dashboard; adding the first one creates the page's conversation. Comparing a rendered draft with a reference is not available: no production-capable preview adapter exists. The OpenAI image path has not been verified, and the panel says so when the provider reports that.

## Ampersands

WordPress's HTML filter cannot keep an `&` that sits in a block's field data (the filter rewrites `\u0026` to `\u0026amp;`, so the page would show the wrong text), and the proposal check refuses such markup. Conversations therefore tell the model to write "and" in block field values; `&` in ordinary body text is fine and is written as `&amp;` for it. When a proposal still contains one (in a field, or in a URL attribute, where "and" would break the link and `%26` is the way to write a literal `&`), the refusal names the cause and the fix instead of the generic "unsafe HTML" message. Text copied from a design that contains `&` will read "and" in block fields.
