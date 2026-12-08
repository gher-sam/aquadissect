# Rabbitfish guided-clip editor

Status: Implemented but awaiting faculty validation. Software checks do not
establish anatomical accuracy, continuity, safe physical procedure or learning
effectiveness. Release verification is recorded separately below as available.

## Where faculty upload clips

1. Sign in as an administrator or instructor.
2. Open **Species content**, find the required Rabbitfish source version, and
   select **View details → Manage guided clips**.
3. Expand a step and select **Upload clip** or **Replace clip**. Choose an MP4 or
   WebM of no more than ten seconds and 80 MiB. Supply its caption, source,
   usage licence and AI-generation declaration, then choose **Check and attach
   clip**. Longer clips are rejected, not silently trimmed.
   **Preview clip** opens that step's video and caption separately.
4. Use **Add clip step** for another clip. Faculty enter the title, instructions
   and learner task. **Move up/Move down** positions clip steps while retaining
   every required anatomy/activity step in its original relative order. New clips
   start before the final knowledge check, which remains last.
5. **Save working draft** before leaving. Reopening the same source version with
   the same account resumes the private working draft for 24 hours. A failed
   upload retains the last saved copy; retry after correcting the reported issue.
6. Use **Preview sequence** to check clips and instructions in order. Confirm
   the specimen, tray, tools, handling and action continuity through faculty
   review. The software does not infer scientific correctness from the video.
7. Enter a unique new version, such as `1.3.1`, then choose **Save new draft
   version**. Close and refresh Species content. Send the saved version for
   independent faculty review. Administrator publication and section assignment
   remain separate actions; no existing assignment changes automatically.

Closing the editor saves complete edited step text first. Browser reload or
navigation warns about unsaved text. Upload-detail fields must be submitted
before leaving; the original files remain on the faculty member's device.
Cancel removes temporary playback files. Working drafts expire after 24 hours;
the scheduler removes expired storage every five minutes.

## Faculty wording helper

**Clarify wording** prepares a prompt for the faculty member's existing assistant.
It preserves actions, order, anatomical terms, measurements, tools, specimen
position and safety warnings, and asks the assistant to flag missing information.
Copy manually when the browser's clipboard API is unavailable on a classroom
HTTP installation. Paste the suggestion alongside the original instructions and
choose **Accept reviewed wording** only after comparison. This changes the local
editor text; save the working draft to retain it. **Keep current wording** leaves
the instructions unchanged. This copy-and-paste helper works without an API key.

## Draft reading steps with AI

1. On the instructor dashboard, open **Guided lessons** and select **Create guided
   lesson**. The same editor is available in **Species content**.
2. Select **Draft with AI**. Enter the learning objective and the
   teaching notes that students should read. Select **Generate suggestions** to
   send these two fields to OpenAI. Use course material only. The application
   does not attach student records, media or the source lesson to the request.
3. Compare the suggested titles, instructions and learner tasks with your notes.
   Edit any wording and select **Include this step** for each step you want.
   Choose **Add selected steps**. Leaving the suggestions window before this
   action discards the suggestions.
4. The readings appear before the final knowledge check. You can move, edit or
   remove them. Use **Save working draft** to keep your changes. A reading can
   be saved without a video. Its AI-assisted label follows it into the new
   lesson version, including after the wording is edited.
5. Preview the sequence and save a new draft version. Submit it for independent
   faculty review through **Species content**. An administrator publishes the
   reviewed version before it can be assigned to students.

If AI is unavailable, continue editing the existing lesson and clips manually.
Old lesson versions and their class assignments stay accessible under the usual
access rules.

To enable drafting, set `LESSON_AI_OPENAI_API_KEY` in the server's private
environment and refresh Laravel's configuration cache if it is in use. The
default `LESSON_AI_OPENAI_MODEL` is `gpt-6-sol`. Guided Lessons, Teaching
Modules and Reef Help share this setting. A replacement model
must support the Responses API and structured JSON output. Leave the key empty
to use manual authoring only. Test the connection with a short sample objective
and teaching notes before making the feature available to instructors.

## Storage, limits and operator setup

- Temporary state is encrypted and account/package scoped under private
  `guided-clip-drafts` storage. Uploaded names are replaced with generated names.
  Temporary material is excluded from source downloads, Git and academic clones.
- The server verifies and decodes each video with FFprobe and FFmpeg. Configure
  `AQUADISSECT_FFMPEG_BINARY` and `AQUADISSECT_FFPROBE_BINARY` when the binaries
  are unavailable on the server path. Playback copies are silent H.264 MP4,
  at most 1280×720 with aspect ratio retained, 24 fps and at most 3 MiB.
- Archives support 250 MiB compressed and 500 MiB expanded, retaining path,
  file-count, type and hash checks. Configure PHP upload/post limits above the
  250 MiB package size (including multipart overhead), HTTP body limits at least
  256 MiB, and PHP worker/proxy timeouts sufficient for conversion and verification
  (300 seconds is the production setting). Apache uses `LimitRequestBody` and
  `ProxyTimeout`; Nginx installations need matching `client_max_body_size` and
  FastCGI limits. The editor shows estimated cumulative package size.
- Editing and preview endpoints use the existing active-account, role, password,
  CSRF and source-content authorization. Program Heads review content but do not
  edit it. Each actor can access only their own temporary drafts.
- Saves create immutable new package IDs and record actor IDs, source/new versions
  and content hashes. Original packages, publication state, progress, results,
  quiz definitions and notebook drafts remain intact. The new uploader cannot
  approve or publish its own content.
- Prepared offline copies continue to use the existing account, section and
  package-version controls. Students must receive an approved, published and
  assigned version before preparing its clips. The existing saving deterrents
  and limits remain in force.

## Engineering checks

On December 2, 2026, isolated Chromium checks at 1366 × 768 and 390 × 844
covered manual authoring without an AI key, recovery from a failed generation,
editing and selecting a suggestion, preservation of existing edits, preview and
saving. The checks used synthetic course notes and simulated provider responses.
They did not exercise a live OpenAI account or record faculty acceptance.

The production build succeeded. The isolated suite passed 238 PHP tests with
one skipped and all 133 JavaScript tests. The release stopped before staging
because Windows denied Git Bash access when starting the deployment recovery
test. The checkout also could not resolve GitHub's hostname. Production
deployment and live provider connectivity were unverified at that time.

On December 7, 2026, a synthetic objective and two short teaching notes were passed through the production Guided Lesson service. The server was configured for `gpt-6-luna`, and the provider returned HTTP 200, identified the same model, and supplied one reading suggestion. This point-in-time check used no teaching records and saved no lesson.

Synthetic PHP tests cover 72 clips, original record/file preservation, owner and
role restrictions, core-step order, invalid references, stale revisions, repeat
saves, failed commits, expiry/cancellation, media range responses and review gates.
The real video-processing test covers a ten-second clip, MP4/WebM, portrait and
non-square-pixel aspect ratios, audio/metadata removal, invalid input, excess
duration and unavailable processing tools. JavaScript tests cover clip movement
and explicit acceptance of suggested wording.

On November 10, 2026, isolated synthetic browser checks passed in desktop Chrome
and Firefox, including a 390 × 844 responsive viewport. They covered replacement,
excess-duration rejection with the previous clip retained, playback and seeking,
keyboard movement and focus, the final-quiz boundary, manual prompt copying,
explicit wording acceptance, ordered preview, version collisions and new-draft
saving. A synthetic independently reviewed and assigned version was prepared in
a supported loopback browser context, reopened with browser networking disabled,
and supported playback and seeking to five seconds; all three anatomy images
loaded offline.
These fixture reviews are engineering tests and confer no approval on live
content. Physical mobile-device validation remains separate from responsive
browser checks. Release availability requires the normal deployment and live
verification.
