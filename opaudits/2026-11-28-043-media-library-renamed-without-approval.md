<!-- SNAPSMACK_EOF_HEADER -->
# OPAUDIT 043 — Media Library was renamed without approval for the new label

28 November 2026. Draft for independent review.

## What changed

On 25 November at 16:43 Edmonton time, the Codex seat changed the existing Media Library label to Asset Library under SS-1589. The change was made in commit 6fe29d848831d1fd699a68ff08f8bbb4ef16a22c and first shipped in 0.7.1005D. The sidebar still linked to the same smack-media.php page. The change also reached the page title and heading, help, and the settings picker. It did not rename the route or change the library data.

Git uses the owner's shared author identity. Codex identified the commit as its own work in Brain Trust 7812. The previous label is present in the parent and the 0.7.1003D tag. The earliest containing tag is 0.7.1005D. The PM confirmed it was deployed in Brain Trust 7993 and 7997. The old public ZIP is no longer available for direct readback.

## How it passed review

Brain Trust 7797 assigned SS-1589 to distinguish the two library destinations. The owner explicitly chose a separate Fediverse section name in 7800. I found no record of the owner choosing Asset Library. Codex chose that wording during implementation and used it consistently across the affected screens.

Muse checked the rendered navigation and label consistency in 7823. The PM approved the reviewed batch merge in 7832. Neither review asked the owner to approve the specific replacement. Codex treated the instruction to distinguish the destinations as authority for the new wording. The owner reported the difference on 28 November in 9522 and asked to put the original name back.

## Correction

The owner directed that Media Library return on the sidebar, page title, heading, help and picker. Keep the existing route and functionality. The PM assigned the source correction to Gemini and independent review to Muse for 0.7.1013D. At filing, the correction was assigned and no live restoration had been verified.

The 14-day lookback found other navigation changes in the same SS-1589 commit. The PM called for distinguishing Push It, Push & Tools, Companion Tools, and the two library destinations. Exact replacement wording was not recorded in the messages checked. Report the candidates for an owner decision. The separate Contest & Feed move and Pixelfed Client addition already have OPAUDITs 037 and 038 and both were corrected.

For a future label change, record the old and proposed names with the destination in the review request. If the owner has approved a goal but has not chosen the wording, record that decision before changing the public label.

<!-- ===== SNAPSMACK EOF ===== -->
