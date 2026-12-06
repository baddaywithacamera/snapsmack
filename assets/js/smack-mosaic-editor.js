// Select, arrange and preview photographs in the mosaic editor.
// Requires: ss-engine-mosaic.js, ss-engine-columns.js, ss-engine-rows.js
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the JavaScript SNAPSMACK EOF marker.
    (function () {
        var settings      = document.currentScript.dataset;
        var BASE          = settings.base;
        var mosaicId      = Number(settings.mosaicId);
        var selectedIds   = JSON.parse(settings.selectedIds).map(Number);
        var focusPositions = JSON.parse(settings.focusPositions);
        // SS-1796: COLD SNAP arranges with a size weight per photo and with
        // mirrored sections, not only the order (mode_take.py weights_by_idx and
        // mirrored_groups). Kept here the same way: weights by image ID (-1, 1
        // or 2; no entry is the normal size), mirrors as lists of image IDs.
        var mosaicWeights = {};
        var storedWeights = JSON.parse(settings.mosaicWeights || '{}') || {};
        Object.keys(storedWeights).forEach(function (id) {
            var w = Number(storedWeights[id]);
            if (w === -1 || w === 1 || w === 2) mosaicWeights[String(Number(id))] = w;
        });
        var mirroredGroups = (JSON.parse(settings.mosaicMirrors || '[]') || []).filter(Array.isArray)
            .map(function (group) { return group.map(Number); });
        var allAssets     = {};   // id → {id, asset_name, asset_path}
        var pickerOrder   = [];   // ids in the order the server returned them
        var lastPickIndex = null; // anchor for shift-click range selection
        var usedInMosaic  = {};   // id → "Mosaic title (#7)" for photos already placed
        var searchTimer   = null;
        var dragSrcIndex  = null;
        var pickerOpen    = false;
        var previewRevision = 0;
        var previewFrame = null;
        var previewResizeTimer;
        var savedMosaic;

        // --- Bootstrap ---
        document.addEventListener('DOMContentLoaded', function () {
            savedMosaic = JSON.stringify(mosaicFields());
            bindPreviewEdits(document.getElementById('mosaic-preview'));
            window.addEventListener('resize', function () {
                clearTimeout(previewResizeTimer);
                previewResizeTimer = setTimeout(updatePreview, 150);
            });
            window.addEventListener('beforeunload', function (event) {
                if (savedMosaic === JSON.stringify(mosaicFields())) return;
                event.preventDefault();
                event.returnValue = true;
            });
            loadAssets();
            document.getElementById('mosaic-gap').addEventListener('input', updatePreview);
            document.getElementById('mosaic-emphasis').addEventListener('change', updatePreview);
            document.getElementById('mosaic-layout').addEventListener('change', function () {
                syncLayoutControls();
                updatePreview();
            });
            syncLayoutControls();

            document.getElementById('picker-scope').addEventListener('change', loadAssets);
            document.getElementById('picker-hide-used').addEventListener('change', renderPickerGrid);
            // Debounced: the search runs server-side so it can reach past the
            // display cap, but not on every keystroke.
            document.getElementById('picker-search').addEventListener('input', function () {
                clearTimeout(searchTimer);
                searchTimer = setTimeout(loadAssets, 250);
            });
        });

        function loadAssets() {
            // "all", or "bucket:<postId>" — the post is carried in the value so
            // the dropdown can offer any post's bucket, not only the one this
            // builder happened to be opened from.
            var raw    = document.getElementById('picker-scope').value;
            var isBkt  = raw.indexOf('bucket:') === 0;
            var scope  = isBkt ? 'bucket' : 'all';
            var postId = isBkt ? parseInt(raw.split(':')[1], 10) : 0;
            var q      = document.getElementById('picker-search').value.trim();

            // keep: the photos already in this mosaic. The server returns them
            // whatever the scope or cap, so narrowing the picker can never blank
            // the tiles of photos this mosaic actually contains.
            ajax('list_assets', { scope: scope, post_id: postId, q: q, keep: JSON.stringify(selectedIds) }, function (resp) {
                pickerOrder  = [];
                lastPickIndex = null;   // grid order just changed; old anchor is meaningless
                usedInMosaic = resp.used || {};
                (resp.images || []).forEach(function (a) {
                    allAssets[a.id] = a;
                    pickerOrder.push(parseInt(a.id, 10));
                });
                // Known, so the strip and preview can draw them — but deliberately
                // NOT in pickerOrder, so the grid still shows only what the scope
                // and search asked for.
                (resp.extra || []).forEach(function (a) { allAssets[a.id] = a; });
                renderPickerCount(resp);
                renderPickerGrid();
                renderSelected();
                updatePreview();
            });
        }

        function renderPickerCount(resp) {
            var el = document.getElementById('picker-count');
            if (!el) return;
            var total = resp.total || 0;
            if (total === 0) {
                el.textContent = resp.scope === 'bucket'
                    ? 'This post has no photos in its bucket yet. Add them in the post editor, or switch to All gallery photos.'
                    : 'No photos match.';
                return;
            }
            // Never let a capped list look like the whole list.
            el.textContent = resp.capped
                ? 'Showing the ' + resp.shown + ' newest of ' + total + ' matching photos — search by name to reach the rest.'
                : 'Showing all ' + total + ' photo' + (total === 1 ? '' : 's') + '.';
        }

        // --- Picker toggle ---
        window.togglePicker = function () {
            var el = document.getElementById('asset-picker');
            pickerOpen = !pickerOpen;
            el.style.display = pickerOpen ? 'block' : 'none';
        };

        // --- Picker grid ---
        function renderPickerGrid() {
            var grid     = document.getElementById('asset-picker-grid');
            var hideUsed = document.getElementById('picker-hide-used').checked;
            var html     = '';
            var hidden   = 0;
            var webExts  = ['jpg','jpeg','png','gif','webp','avif','svg','bmp'];

            // pickerOrder, not Object.keys(allAssets): allAssets accumulates every
            // photo ever loaded this session so selected tiles survive a scope
            // change, but the GRID must only show the current scope's photos.
            pickerOrder.forEach(function (idNum) {
                var a = allAssets[idNum];
                if (!a) return;
                var id   = idNum;
                var ext  = (a.asset_path.split('.').pop() || '').toLowerCase();
                var sel  = selectedIds.indexOf(id) !== -1;
                var used = usedInMosaic[id];

                // A photo already in THIS mosaic is not "used elsewhere" — hiding
                // it would make deselecting it impossible.
                if (used && !sel && hideUsed) { hidden++; return; }

                var dim = (used && !sel) ? 'opacity:.42;' : '';
                html += '<div onclick="toggleAsset(event,' + id + ')" title="' + (used && !sel ? 'Already in ' + esc(used) : esc(a.asset_path.split('/').pop() || ''))
                      + '" style="cursor:pointer;position:relative;aspect-ratio:1;' + dim
                      + 'border:2px solid ' + (sel ? 'var(--accent)' : 'transparent') + ';border-radius:3px;overflow:hidden;background:var(--input-bg, #111);">';
                if (webExts.indexOf(ext) !== -1) {
                    // contain, not cover: a cropped square makes a portrait, a landscape
                    // and a square look identical — useless when you are picking photos
                    // for an arrangement that is entirely about their shape.
                    html += '<img src="' + esc(BASE + a.asset_path) + '" class="img-contain" loading="lazy">';
                } else {
                    html += '<div style="display:flex;align-items:center;justify-content:center;height:100%;color:var(--dim);font-size:10px;">' + esc(ext.toUpperCase()) + '</div>';
                }
                if (sel) {
                    html += '<div style="position:absolute;top:3px;right:3px;background:var(--accent);color:var(--text-muted, #111);'
                          + 'border-radius:50%;width:18px;height:18px;display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:700;">✓</div>';
                }
                // Say WHY it is greyed out. A dimmed tile with no reason on it is
                // indistinguishable from a broken thumbnail.
                if (used && !sel) {
                    html += '<div style="position:absolute;left:0;right:0;bottom:0;background:rgba(0,0,0,.72);color:var(--text, #fff);'
                          + 'font-size:9px;line-height:1.25;padding:2px 3px;text-align:center;">IN ' + esc(used) + '</div>';
                }
                html += '</div>';
            });

            if (!html) {
                grid.innerHTML = '<p style="color:var(--dim);font-size:12px;grid-column:1/-1;">'
                               + (hidden ? 'All ' + hidden + ' photo' + (hidden === 1 ? ' is' : 's are') + ' already used in another mosaic. Untick the box above to see them.'
                                         : 'No photos found.')
                               + '</p>';
                return;
            }
            if (hidden) {
                html += '<p style="color:var(--dim);font-size:11px;grid-column:1/-1;margin:6px 0 0;">'
                      + hidden + ' photo' + (hidden === 1 ? '' : 's') + ' hidden — already used in another mosaic.</p>';
            }
            grid.innerHTML = html;
        }

        function esc(s) {
            return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;')
                            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }

        window.toggleAsset = function (evt, id) {
            id = parseInt(id, 10);
            var idx = pickerOrder.indexOf(id);

            if (evt && evt.shiftKey && lastPickIndex !== null && idx !== -1) {
                // Shift-click grabs the whole run between your last pick and this
                // one, and only ADDS — a range drag can build the selection but
                // never silently strip it.
                var lo = Math.min(lastPickIndex, idx), hi = Math.max(lastPickIndex, idx);
                for (var k = lo; k <= hi; k++) {
                    var rid = pickerOrder[k];
                    if (selectedIds.indexOf(rid) === -1) selectedIds.push(rid);
                }
            } else {
                var i = selectedIds.indexOf(id);
                if (i === -1) selectedIds.push(id); else selectedIds.splice(i, 1);
            }
            lastPickIndex = idx;
            renderPickerGrid();
            renderSelected();
            updatePreview();
        };

        // --- Selected strip ---
        function renderSelected() {
            var el = document.getElementById('mosaic-selected');
            if (selectedIds.length === 0) {
                el.innerHTML = '<p class="dim" style="padding:12px;margin:0;font-size:12px;">No images selected.</p>';
                return;
            }
            var html = '';
            selectedIds.forEach(function (id, i) {
                var a = allAssets[id];
                if (!a) return;
                html += '<div class="mosaic-thumb-wrap" draggable="true" data-index="' + i + '"'
                      + ' ondragstart="dragStart(event,' + i + ')" ondragend="dragEnd()" ondragover="dragOver(event)" ondragleave="dragLeave(event)" ondrop="dragDrop(event,' + i + ')"'
                      + ' style="position:relative;width:72px;height:72px;border:1px solid var(--border);border-radius:3px;overflow:hidden;cursor:grab;flex-shrink:0;background:var(--input-bg, #111);">'
                      // draggable=false: without it the browser starts dragging the PHOTO
                      // instead of the tile, which is the classic "drag does nothing".
                      // object-fit:contain (not cover): a cropped square hides whether the
                      // photo is portrait, landscape or square — the one thing that matters
                      // when the arrangement setting is about exactly that.
                      + '<img src="' + esc(BASE + a.asset_path) + '" draggable="false" style="width:100%;height:100%;object-fit:contain;pointer-events:none;" loading="lazy">'
                      + '<div style="position:absolute;left:2px;bottom:2px;display:flex;gap:2px;">'
                      + '<button type="button" onclick="moveAsset(' + i + ',-1)" title="Move left" aria-label="Move image left"'
                      + ' style="background:rgba(0,0,0,.72);border:none;color:var(--text, #fff);cursor:pointer;width:20px;height:20px;padding:0;line-height:1;">&#8249;</button>'
                      + '<button type="button" onclick="moveAsset(' + i + ',1)" title="Move right" aria-label="Move image right"'
                      + ' style="background:rgba(0,0,0,.72);border:none;color:var(--text, #fff);cursor:pointer;width:20px;height:20px;padding:0;line-height:1;">&#8250;</button>'
                      + '</div>'
                      + '<button type="button" onclick="removeAsset(' + i + ')" title="Remove"'
                      + ' style="position:absolute;top:2px;right:2px;background:rgba(0,0,0,.65);border:none;color:var(--danger, #ff5555);cursor:pointer;'
                      + 'width:18px;height:18px;border-radius:50%;font-size:13px;line-height:1;padding:0;display:flex;align-items:center;justify-content:center;">×</button>'
                      + '</div>';
            });
            el.innerHTML = html;
        }

        window.removeAsset = function (index) {
            selectedIds.splice(index, 1);
            renderPickerGrid();
            renderSelected();
            updatePreview();
        };

        window.moveAsset = function (index, direction) {
            var target = index + direction;
            if (target < 0 || target >= selectedIds.length) return;
            var moved = selectedIds.splice(index, 1)[0];
            selectedIds.splice(target, 0, moved);
            renderSelected();
            updatePreview();
        };

        // --- Drag reorder ---
        // Drag feedback. Previously the reorder worked but looked identical to a
        // failed drag: nothing dimmed, nothing marked where the tile would land.
        function clearDropMarks() {
            var t = document.querySelectorAll('.mosaic-thumb-wrap');
            for (var i = 0; i < t.length; i++) {
                t[i].style.outline = '';
                t[i].style.opacity = '';
            }
        }
        window.dragStart = function (e, i) {
            dragSrcIndex = i;
            e.dataTransfer.effectAllowed = 'move';
            try { e.dataTransfer.setData('text/plain', String(i)); } catch (err) {}
            var src = document.querySelector('.mosaic-thumb-wrap[data-index="' + i + '"]');
            if (src) src.style.opacity = '.35';
        };
        window.dragEnd   = function () { dragSrcIndex = null; clearDropMarks(); };
        window.dragOver  = function (e) {
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
            var tile = e.target && e.target.closest ? e.target.closest('.mosaic-thumb-wrap') : null;
            if (tile && String(tile.getAttribute('data-index')) !== String(dragSrcIndex)) {
                tile.style.outline = '2px solid var(--accent)';
            }
        };
        window.dragLeave = function (e) {
            var tile = e.target && e.target.closest ? e.target.closest('.mosaic-thumb-wrap') : null;
            if (tile) tile.style.outline = '';
        };
        // Drop on empty space in the strip = move to the end.
        window.dragDropEnd = function (e) {
            if (e.target && e.target.closest && e.target.closest('.mosaic-thumb-wrap')) return;
            e.preventDefault();
            if (dragSrcIndex === null) return;
            var moved = selectedIds.splice(dragSrcIndex, 1)[0];
            selectedIds.push(moved);
            dragSrcIndex = null;
            clearDropMarks();
            renderSelected();
            updatePreview();
        };
        window.dragDrop  = function (e, target) {
            e.preventDefault();
            e.stopPropagation();   // don't also fire the container's "move to end"
            clearDropMarks();
            if (dragSrcIndex === null || dragSrcIndex === target) { dragSrcIndex = null; return; }
            var moved = selectedIds.splice(dragSrcIndex, 1)[0];
            selectedIds.splice(target, 0, moved);
            dragSrcIndex = null;
            renderSelected();
            updatePreview();
        };

        function focalValue(value) {
            value = parseFloat(value);
            return isFinite(value) ? Math.max(0, Math.min(100, value)) : 50;
        }


        // --- Live preview ---
        function currentLayout() {
            return document.getElementById('mosaic-layout').value;
        }

        // The weights of the photos still in the mosaic, keyed by image ID.
        function currentWeights() {
            var out = {};
            selectedIds.forEach(function (id) {
                var w = mosaicWeights[String(id)];
                if (w === -1 || w === 1 || w === 2) out[String(id)] = w;
            });
            return out;
        }

        // The mirrored groups that are still a contiguous run of the current
        // order, as COLD SNAP's mirror_positions (mode_take.py:2144) sends
        // them; a group broken up by a swap is not sent. The site refuses
        // mirrors on a plain columns, rows, square, masonry or one-column
        // layout without sized tiles (core/mosaic-contract.php), so none are
        // sent there.
        function currentMirrors(weights) {
            var plain = ['columns', 'rows', 'square', 'masonry', 'one-column'].indexOf(currentLayout()) !== -1;
            if (plain && !Object.keys(weights).length) return [];
            return mirroredGroups.filter(function (group) {
                var start = selectedIds.indexOf(group[0]);
                if (start === -1 || group.length < 2) return false;
                return group.every(function (id, i) { return selectedIds[start + i] === id; });
            });
        }

        function mosaicFields() {
            var gap = parseInt(document.getElementById('mosaic-gap').value, 10);
            var weights = currentWeights();
            return {
                title: document.getElementById('mosaic-title').value.trim() || 'Untitled Mosaic',
                asset_ids: JSON.stringify(selectedIds),
                focus_positions: JSON.stringify(focusPositions),
                gap: Number.isFinite(gap) ? Math.max(0, Math.min(20, gap)) : 4,
                emphasis: document.getElementById('mosaic-emphasis').value,
                layout: currentLayout(),
                mosaic_weights: JSON.stringify(weights),
                mosaic_mirrors: JSON.stringify(currentMirrors(weights))
            };
        }

        function updatePreview() {
            var revision = ++previewRevision;
            var container = document.getElementById('mosaic-preview');
            var status = document.getElementById('mosaic-preview-status');
            if (previewFrame) { previewFrame.remove(); previewFrame = null; }
            status.textContent = '';
            if (selectedIds.length === 0) {
                container.replaceChildren();
                container.removeAttribute('style');
                container.removeAttribute('data-mosaic');
                status.textContent = 'Add images to see preview.';
                return;
            }

            var data = mosaicFields();
            data.mosaic_id = mosaicId;
            data.post_id = settings.postId;
            status.textContent = 'Updating preview…';
            ajax('preview_mosaic', data, function (resp) {
                if (revision !== previewRevision) return;
                if (!resp.ok) {
                    container.replaceChildren();
                    status.textContent = resp.error || 'Could not update the preview.';
                    return;
                }

                // Let the active public skin lay out its own post column. No
                // scripts run in this frame; the editor runs the shared engines
                // on the prepared public mosaic at that measured width.
                var frame = document.createElement('iframe');
                frame.className = 'mosaic-preview-measure';
                frame.setAttribute('sandbox', 'allow-same-origin');
                frame.setAttribute('aria-hidden', 'true');
                frame.tabIndex = -1;
                frame.style.width = window.innerWidth + 'px';
                frame.onload = function () {
                    if (revision !== previewRevision) return;
                    var block = frame.contentDocument.querySelector('.snap-mosaic[data-mosaic], .snap-mosaic-wall');
                    if (block && block.clientWidth) {
                        renderPublicMosaic(container, block);
                        status.textContent = '';
                    } else {
                        container.replaceChildren();
                        status.textContent = 'The active skin did not render a mosaic.';
                    }
                    frame.remove();
                    previewFrame = null;
                };
                var skinDocument = new DOMParser().parseFromString(resp.html, 'text/html');
                skinDocument.querySelectorAll('script').forEach(function (script) { script.remove(); });
                frame.srcdoc = '<!doctype html>' + skinDocument.documentElement.outerHTML;
                previewFrame = frame;
                document.body.appendChild(frame);
            }, function () {
                if (revision !== previewRevision) return;
                container.replaceChildren();
                status.textContent = 'Could not update the preview.';
            });
        }

        function renderPublicMosaic(container, block) {
            var width = block.clientWidth;
            Array.from(container.attributes).forEach(function (attribute) {
                if (attribute.name !== 'id') container.removeAttribute(attribute.name);
            });
            Array.from(block.attributes).forEach(function (attribute) {
                container.setAttribute(attribute.name, attribute.value);
            });
            container.style.width = width + 'px';
            container.style.maxWidth = 'none';
            container.replaceChildren();

            if (container.hasAttribute('data-mosaic')) {
                window.SnapMosaic.renderMosaic(container);
                bindCropPanning(container);
            } else {
                var geometry = block.ownerDocument.defaultView.getComputedStyle(block);
                container.style.width = block.getBoundingClientRect().width + 'px';
                container.style.boxSizing = 'border-box';
                [
                    '--ss-cols', '--ss-column-width', '--ss-row-height', '--ss-square-cols',
                    '--ss-gap', '--scroll-border-width', 'padding-left', 'padding-right',
                    'font-family', 'font-size', 'line-height'
                ].forEach(function (property) {
                    container.style.setProperty(property, geometry.getPropertyValue(property));
                });
                block.querySelectorAll('.ss-masonry-item').forEach(function (item) {
                    // Keep the public engine's tile class and dimensions without
                    // nesting an editing button inside a navigable link.
                    var tile = document.importNode(item, true);
                    tile.removeAttribute('href');
                    container.appendChild(tile);
                });
                if (container.classList.contains('ss-masonry')) window.SSColumns.init(container);
                if (container.classList.contains('ss-scroll-wall')) window.SSRows.init(container);
            }

            container.querySelectorAll('.mosaic-item, .ss-masonry-item').forEach(function (tile) {
                tile.querySelector('img').draggable = false;
                var remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'mosaic-preview-remove';
                remove.setAttribute('aria-label', 'Remove photo from mosaic');
                remove.textContent = '×';
                tile.appendChild(remove);
                // COLD SNAP's own labels, as buttons so nothing depends on a
                // precise drag (design 13010).
                if (selectedIds.length > 1) {
                    [['1', 'Make larger', '+'], ['-1', 'Make smaller', '−']].forEach(function (spec) {
                        var size = document.createElement('button');
                        size.type = 'button';
                        size.className = 'mosaic-preview-size mosaic-preview-size--' + (spec[0] === '1' ? 'larger' : 'smaller');
                        size.dataset.step = spec[0];
                        size.setAttribute('aria-label', spec[1]);
                        size.title = spec[1];
                        size.textContent = spec[2];
                        tile.appendChild(size);
                    });
                }
            });
        }

        function previewTile(event) {
            return event.target.closest('.mosaic-item, .ss-masonry-item');
        }

        function selectedIndex(tile) {
            return selectedIds.indexOf(Number(tile.querySelector('img').dataset.assetId));
        }

        // SS-1796: DRAG ONE PREVIEW TILE ONTO ANOTHER SWAPS THEM, WHATEVER THEIR
        // SIZES. Copied from COLD SNAP, the desktop mosaic tool Sean arranges
        // with: swap_rows (tools/coldsnap/coldsnap_qt/mode_take.py:2317) swaps
        // the two positions and nothing else, and its preview's drop handler
        // (mode_take.py:338-343) emits the swap for ANY two tiles. This editor
        // used to refuse tiles of different sizes ("Choose a tile of the same
        // size to swap"), a rule COLD SNAP never had; it is the limit Sean hit
        // on mosaic #14. In a template layout the photo takes the size of the
        // slot it moves into, exactly as in COLD SNAP's preview.
        window.swapPreviewTiles = function (first, second) {
            if (first === second || first < 0 || second < 0) return;
            if (first >= selectedIds.length || second >= selectedIds.length) return;
            var held = selectedIds[first];
            selectedIds[first] = selectedIds[second];
            selectedIds[second] = held;
            renderSelected();
            updatePreview();
        };

        // SS-1796 piece 2: MAKE LARGER / MAKE SMALLER, copied from COLD SNAP's
        // resize_preview_row (mode_take.py:2365): one step up or down through
        // -1, normal, 1, 2, clamped at both ends; offered whenever the mosaic
        // has more than one photo (canvas.py add_mosaic_photo_actions).
        window.resizePreviewTile = function (index, direction) {
            if (index < 0 || index >= selectedIds.length || selectedIds.length < 2) return;
            var id = String(selectedIds[index]);
            var next = Math.max(-1, Math.min(2, (mosaicWeights[id] || 0) + (Number(direction) > 0 ? 1 : -1)));
            if (next === 0) delete mosaicWeights[id];
            else mosaicWeights[id] = next;
            updatePreview();
        };

        // SS-1796 piece 3: MOVE THIS IMAGE EARLIER / LATER, copied from COLD
        // SNAP's move_preview_row (mode_take.py:2326): the photo trades places
        // with its neighbour in the order, one step, never past either end.
        window.movePreviewTile = function (index, delta) {
            var target = index + (Number(delta) > 0 ? 1 : -1);
            if (index < 0 || index >= selectedIds.length || target < 0 || target >= selectedIds.length) return;
            var held = selectedIds[index];
            selectedIds[index] = selectedIds[target];
            selectedIds[target] = held;
            renderSelected();
            updatePreview();
        };

        // The right-click menu on a preview tile: COLD SNAP's own commands and
        // labels, each enabled under COLD SNAP's own condition
        // (canvas.py add_mosaic_photo_actions). Only the commands this editor
        // has so far are listed.
        var tileMenu = null;
        function closeTileMenu() {
            if (tileMenu) { tileMenu.remove(); tileMenu = null; }
        }
        function openTileMenu(event, index) {
            closeTileMenu();
            var count = selectedIds.length;
            tileMenu = document.createElement('div');
            tileMenu.className = 'mosaic-tile-menu';
            tileMenu.setAttribute('role', 'menu');
            [
                ['Move this image earlier', index > 0, function () { window.movePreviewTile(index, -1); }],
                ['Move this image later', index < count - 1, function () { window.movePreviewTile(index, 1); }],
                ['Make larger', count > 1, function () { window.resizePreviewTile(index, 1); }],
                ['Make smaller', count > 1, function () { window.resizePreviewTile(index, -1); }],
                ['Exclude this image', count > 1, function () { window.removeAsset(index); }]
            ].forEach(function (spec) {
                var item = document.createElement('button');
                item.type = 'button';
                item.setAttribute('role', 'menuitem');
                item.textContent = spec[0];
                item.disabled = !spec[1];
                item.addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    closeTileMenu();
                    spec[2]();
                });
                tileMenu.appendChild(item);
            });
            document.body.appendChild(tileMenu);
            tileMenu.style.left = Math.min(event.pageX, window.scrollX + window.innerWidth - tileMenu.offsetWidth - 8) + 'px';
            tileMenu.style.top = event.pageY + 'px';
            var first = tileMenu.querySelector('button:not([disabled])');
            if (first) first.focus();
        }
        document.addEventListener('pointerdown', function (event) {
            if (tileMenu && !tileMenu.contains(event.target)) closeTileMenu();
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') closeTileMenu();
        });

        function bindPreviewEdits(container) {
            container.addEventListener('contextmenu', function (event) {
                var tile = previewTile(event);
                if (!tile) return;
                var index = selectedIndex(tile);
                if (index === -1) return;
                event.preventDefault();
                openTileMenu(event, index);
            });
            var sourceTile = null;
            container.addEventListener('pointerdown', function (event) {
                sourceTile = event.button === 0 && !event.altKey && !event.target.closest('button')
                    ? previewTile(event) : null;
            });
            container.addEventListener('pointerup', function (event) {
                var source = sourceTile;
                var target = previewTile(event);
                sourceTile = null;
                if (!source || !target || source === target || !container.contains(source)) return;
                window.swapPreviewTiles(selectedIndex(source), selectedIndex(target));
            });
            container.addEventListener('click', function (event) {
                event.preventDefault();
                var size = event.target.closest('.mosaic-preview-size');
                if (size) {
                    window.resizePreviewTile(selectedIndex(previewTile(event)), Number(size.dataset.step));
                    return;
                }
                if (!event.target.closest('.mosaic-preview-remove')) return;
                var index = selectedIndex(previewTile(event));
                if (index !== -1) window.removeAsset(index);
            });
        }

        function syncLayoutControls() {
            var wrap = document.getElementById('emphasis-wrap');
            if (wrap) wrap.style.display = ['asymmetric', 'one-left', 'one-right', 'three-across', 'one-top'].includes(currentLayout()) ? '' : 'none';
        }

        // Same focal-point drag model used by the GRAMOFSMACK square crop.
        // Movement is enabled only on an axis where object-fit:cover overflows.
        function bindCropPanning(container) {
            var images = JSON.parse(container.dataset.mosaic);
            container.querySelectorAll('.mosaic-item img').forEach(function (image) {
                var frame = image.parentElement;
                var id = image.getAttribute('data-asset-id');
                var asset = images.find(function (item) { return String(item.id) === id; });
                if (!asset || !asset.width || !asset.height) return;

                var scale = Math.max(
                    frame.clientWidth / asset.width,
                    frame.clientHeight / asset.height
                );
                var rangeX = asset.width * scale - frame.clientWidth;
                var rangeY = asset.height * scale - frame.clientHeight;
                if (rangeX <= 1 && rangeY <= 1) return;

                image.style.cursor = 'grab';
                image.addEventListener('mousedown', function (e) {
                    if (e.button !== 0 || !e.altKey) return;
                    e.preventDefault();
                    e.stopPropagation();
                    image.style.cursor = 'grabbing';

                    var focus = focusPositions[id] || { x: 50, y: 50 };
                    var lastX = e.clientX;
                    var lastY = e.clientY;

                    function move(ev) {
                        var dx = ev.clientX - lastX;
                        var dy = ev.clientY - lastY;
                        lastX = ev.clientX;
                        lastY = ev.clientY;

                        if (rangeX > 1) focus.x = Math.max(0, Math.min(100, focus.x - (dx / rangeX) * 100));
                        if (rangeY > 1) focus.y = Math.max(0, Math.min(100, focus.y - (dy / rangeY) * 100));
                        focusPositions[id] = focus;
                        image.style.objectPosition = focus.x + '% ' + focus.y + '%';
                    }

                    function up() {
                        image.style.cursor = 'grab';
                        document.removeEventListener('mousemove', move);
                        document.removeEventListener('mouseup', up);
                    }

                    document.addEventListener('mousemove', move);
                    document.addEventListener('mouseup', up);
                });
            });
        }

        // --- Save ---
        // SS-1795: SAVE MOSAIC said nothing, so Sean pressed it four or five
        // times (mosaic #14). No earlier version ever confirmed a save; this
        // copies the Light Table's save-status pattern (ss-engine-lighttable.js
        // setSaveStatus: Saving… / Saved ✓ / Error). And while a save is in
        // flight the button is disabled: on a NEW mosaic a second press before
        // the first answered sent a second INSERT and made a duplicate mosaic.
        var saving = false;
        // One token per new mosaic on this page. If a save reaches the
        // database but its reply is lost, the retry carries the same token and
        // the server updates the row it already made (Codex 13023).
        var saveToken = '';
        function newSaveToken() {
            var chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
            var bytes = [];
            var c = window.crypto || (typeof crypto !== 'undefined' ? crypto : null);
            if (c && c.getRandomValues) { bytes = Array.from(c.getRandomValues(new Uint8Array(32))); }
            else { for (var i = 0; i < 32; i++) bytes.push(Math.floor(Math.random() * 256)); }
            return bytes.map(function (b) { return chars[b % chars.length]; }).join('');
        }
        function setSaveStatus(state, detail) {
            var status = document.getElementById('mosaic-save-status');
            var button = document.getElementById('mosaic-save-btn');
            if (button) button.disabled = state === 'saving';
            if (!status) return;
            var map = {
                saving: 'Saving…',
                saved:  'Saved ✓' + (detail ? ' ' + detail : ''),
                error:  'Not saved — ' + (detail || 'try again'),
                unknown: 'No reply from the server, so this save is not confirmed. Press SAVE MOSAIC again; it will not make a copy.'
            };
            status.textContent = map[state] || '';
            status.dataset.state = state || '';
        }
        window.saveMosaic = function () {
            if (saving) return;
            if (selectedIds.length === 0) { alert('Select at least one image.'); return; }
            var data = mosaicFields();
            var snapshot = JSON.stringify(data);
            data.mosaic_id = mosaicId;
            if (!Number(mosaicId)) {
                if (!saveToken) saveToken = newSaveToken();
                data.save_token = saveToken;
            }
            saving = true;
            setSaveStatus('saving');
            ajax('save_mosaic', data, function (resp) {
                saving = false;
                if (resp.ok) {
                    savedMosaic = snapshot;
                    mosaicId = resp.id;
                    document.getElementById('mosaic-shortcode').textContent = resp.shortcode;
                    var post = Number(settings.postId);
                    history.replaceState(null, '', 'smack-mosaics.php?edit=' + resp.id + (post > 0 ? '&post=' + post : ''));
                    var now = new Date();
                    setSaveStatus('saved', 'at ' + String(now.getHours()).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0'));
                } else {
                    setSaveStatus('error', resp.error || 'unknown error');
                    alert('Error: ' + (resp.error || 'Unknown error'));
                }
            }, function () {
                saving = false;
                // The save may or may not have reached the database. Pressing
                // again is safe: a new mosaic's retry carries the same token,
                // and an existing mosaic's retry updates the same id.
                setSaveStatus('unknown');
            });
        };

        // --- XHR helper ---
        function ajax(action, data, cb, onFailure) {
            data.action = action;
            var body = Object.keys(data).map(function (k) {
                return encodeURIComponent(k) + '=' + encodeURIComponent(data[k]);
            }).join('&');
            var xhr = new XMLHttpRequest();
            xhr.open('POST', 'smack-mosaics.php', true);
            xhr.setRequestHeader('Content-Type',  'application/x-www-form-urlencoded');
            xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
            xhr.onload = function () {
                if (xhr.status !== 200) { if (onFailure) onFailure(); return; }
                var response;
                try { response = JSON.parse(xhr.responseText); }
                catch (error) { if (onFailure) onFailure(); return; }
                cb(response);
            };
            if (onFailure) xhr.onerror = onFailure;
            xhr.send(body);
        }

    }());
// ===== SNAPSMACK EOF =====
