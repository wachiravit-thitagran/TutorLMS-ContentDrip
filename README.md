# Tutor LMS Content Drip

Scheduled release for Tutor LMS Free (target 4.2.1). No changes to Tutor core.

## Setup
Create all intended topics in Tutor LMS Course Builder > Curriculum first, even empty topics. Tutor LMS owns topic identities, titles and ordering; Content Drip never creates or edits curriculum posts.

WP Admin > Tutor LMS > Content Drip (or Tools > Content Drip): select a course, enable, set activity targets for its real topics and choose the release mode independently. Published activities are counted automatically. Each topic reserves at least one activity, or its greater planned/actual count, including empty locked topics. New topics default to locked when enabled. Renaming a topic, reordering or adding lessons/quizzes does not change its saved release rule, which is keyed by topic ID. Scheduled rules still open when their configured time arrives.

A legacy plan with obsolete reservations or an active aggregate target that would be reduced is not silently discarded. Explicitly confirm reconciliation after reviewing the real curriculum and targets. Create all intended topics before allowing learners to complete the course; the plugin cannot infer topics that have not been created. The interface uses Thai or English according to the administrator locale.

## Behavior
Locked activities stay in the denominator and are excluded from the numerator; missing planned topics/activities reserve progress. Native auto-completion uses the protected stats. Normal learner direct URL, sidebar, lesson/quiz actions, known AJAX handlers and Tutor v4.2.1 REST content routes are guarded. Core REST bodies are redacted. The aggregate Tutor REST topic/curriculum endpoints are conservatively denied while any topic is locked. Enrollment-relative REST routes fail closed if the token viewer is not a WordPress user. Editors may preview, not bypass learner eligibility. `Policy::releaseStatus()` is the sole release calculation; `Plugin::decision()` resolves topic, course and preview policy for all consumers. Front-end locked URLs render Tutor's native permission-denied template with localized notice, the known opening time and a course link; early action and API requests keep their 403 handling. Unmanaged courses retain native behavior.

Optional `require_video` (admin checkbox "Require watching the video to the end before the quiz"; ability policy field) applies only while the policy is enabled. A quiz stays closed until every earlier video lesson in the same topic is complete; quizzes placed before the video (pre-tests) are unaffected. Video lessons then complete only through Tutor's own end-of-playback sync (`sync_video_playback`); the Mark as complete form is refused. Learners opening the quiz URL are redirected to the lesson with a notice; quiz starts and quiz AJAX return `tlcd_watch_video`. Editors may preview the quiz page but not start it unwatched. The end-of-playback signal comes from the browser, so it deters skipping rather than proving viewing. Omitting `require_video` in an update turns it off.

Managed-course quiz progress counts confirmed submissions rather than started, ungraded abandoned or ungraded timed-out attempts. `Plugin::quizState()` is the shared assessment resolver for the theme and integrations. It separates a valid submission from a pass, uses the current passing grade and preserves earlier valid passes across retries. A submitted zero score passes a zero threshold; a started attempt or missing marks do not. In Tutor Strict Mode, eligibility additionally requires every quiz to pass; submitted but failed or pending quizzes can contribute to submission progress without permitting completion or certificate issuance. Unmanaged courses retain native completion behavior. External video URLs need their own access control. Exclude managed routes from full-page/CDN caching and purge cache on policy updates.

## CertPSU
The public filter tlcd_course_completion_allowed accepts (allowed, course_id, user_id). The CertPSU Bridge should check it against the target learner before issuing. This plugin does not change CertPSU or implement manual certificate approval. Tutor's before-completion action omits the target learner ID, so third-party direct calls to the low-level model must explicitly validate the filter. Existing completion records and certificates are not deleted or revoked; review them before enabling or changing a policy.

## Abilities
`tutorlms-content-drip/get-learner-quiz-state` is read-only for an administrator with course edit permission. Provide `course_id`, `quiz_id`, `user_id` to inspect the same effective assessment, submission, passing grade, release, progress and completion policy used by the runtime. Raw Tutor attempt records remain unchanged.
tutorlms-content-drip/get-policy and tutorlms-content-drip/update-policy. Update replaces release rules keyed by topic ID and accepts optional plan rows {topic_id, title, expected_activities}, with a positive ID belonging to a real published topic. Omitted topics use their actual counts; new placeholder rows are rejected. Existing legacy reservations remain protected until an explicit plan replacement with reconcile_legacy=true (when required); omitting plan preserves a previously saved plan. Previously saved legacy aggregate totals remain supported but cannot be changed to create phantom reservations. Course edit permission required; scheduled local_time format YYYY-MM-DDTHH:MM.

## Tests and scope
Unit tests cover PHP 8.1–8.5. Native WordPress/MySQL/Tutor LMS 4.2.1 integration runs on PHP 8.3 and 8.5. The local HTTP regression fixture uses native WordPress login, Tutor enrollment, AJAX and public REST routes, native progress and completion records, re-locking and enrollment-relative access, and native quiz starts. Both source and installable ZIP must pass. Browser UI, token-authenticated REST, actual quiz answer submission, production theme and external CertPSU still need separate staging verification.

## Releases
Push to `main` (or run **CI and package** manually on `main`). The workflow runs the existing PHP/JS tests and WordPress/Tutor integration before building the installable ZIP, then installs that exact ZIP into a clean WordPress and reruns the integration fixture. Only the final publish job has repository write permission; pull requests never publish.

The first release uses the committed plugin header and matching Stable tag. Later releases automatically increment the patch version unless the header has been explicitly advanced beyond the latest release. The ZIP's header and readme are stamped in the build directory only. The tag points to the exact tested commit; reruns reuse an existing tag and never overwrite published release assets. Superseded main runs are not published. Include the opt-out marker `[skip release]` in a push commit message to run CI without publishing.

Each GitHub Release includes `tutor-lms-content-drip.zip` and `tutor-lms-content-drip.zip.sha256`. Verify the checksum before installation or deployment.

GPL-2.0-or-later.
