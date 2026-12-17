/**
 * SNAPSMACK - Sound Library engine
 *
 * Drives smack-sound-library.php: uploads songs one after another with progress, plays
 * them, and saves titles, artists and order. Text from a file only ever goes into an
 * input's value or a text node. ss-engine-admin-csrf.js adds the form token.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */
(function () {
    'use strict';
    var page = document.getElementById('sound-library');
    if (!page) return;
    var el = function (id) { return document.getElementById(id); };
    var list = el('sound-songs'), status = el('sound-status'), progress = el('sound-progress');
    var most = parseInt(page.getAttribute('data-song-bytes'), 10);
    var perUpload = parseInt(page.getAttribute('data-per-upload'), 10);
    var queue = [], busy = false, changed = false;

    function say(text) { status.textContent = text; }
    function edited() { changed = true; say('Not saved yet.'); }

    /** Send one request. done(answer) always gets {ok, error}. */
    function send(fields, done, onProgress) {
        var form = new FormData();
        Object.keys(fields).forEach(function (name) { form.append(name, fields[name]); });
        var xhr = new XMLHttpRequest();
        xhr.open('POST', 'smack-sound-library.php');
        if (onProgress) xhr.upload.onprogress = function (e) { if (e.lengthComputable) onProgress(e.loaded / e.total); };
        xhr.onloadend = function () {
            var answer = null;
            try { answer = JSON.parse(xhr.responseText); } catch (e) {}
            if (!answer || typeof answer !== 'object') {
                answer = { ok: false, error: xhr.status === 413 ? 'Your web host refused it: too large.'
                    : xhr.status === 403 ? 'You are no longer signed in. Reload the page.' : 'The server did not answer. Try again.' };
            }
            if (answer.used) { el('sound-used').textContent = answer.used; el('sound-count').textContent = answer.count; }
            done(answer);
        };
        xhr.send(form);
    }

    function showList() {
        var none = !list.children.length;
        el('sound-empty').hidden = !none;
        el('sound-list').hidden = none;
    }

    function addRow(song) {
        var row = el('sound-row').content.querySelector('tr').cloneNode(true);
        row.setAttribute('data-id', song.id);
        row.setAttribute('data-src', song.src);
        row.querySelector('.sound-title').value = song.title;
        row.querySelector('.sound-artist').value = song.artist;
        row.querySelector('.sound-length').textContent = song.length;
        list.appendChild(row);
        showList();
    }

    // ── Uploading, one file at a time ──
    function take(files) {
        files = Array.prototype.slice.call(files);
        if (!busy) progress.textContent = '';
        files.forEach(function (file, n) {
            var line = document.createElement('li'), name = document.createElement('span'), bar = document.createElement('progress'), said = document.createElement('strong');
            name.textContent = file.name;
            bar.max = 1; bar.value = 0;
            said.textContent = 'Waiting';
            line.appendChild(name); line.appendChild(bar); line.appendChild(said);
            progress.appendChild(line);
            var end = function (text, bad) { bar.remove(); said.textContent = text; line.classList.toggle('sound-refused', !!bad); };
            if (n >= perUpload) return end('Refused: only ' + perUpload + ' songs at a time. Choose it again after these.', true);
            if (file.size > most) return end('Refused: It is larger than ' + page.getAttribute('data-song-size') + '.', true);
            queue.push({ file: file, bar: bar, said: said, end: end });
        });
        next();
    }
    function next() {
        if (busy || !queue.length) return;
        busy = true;
        var job = queue.shift();
        job.said.textContent = 'Uploading';
        send({ action: 'upload', song: job.file }, function (answer) {
            job.end(answer.ok ? 'Added' : 'Refused: ' + (answer.error || 'no reason was given.'), !answer.ok);
            if (answer.ok) addRow(answer.song);
            busy = false;
            next();
        }, function (part) {
            job.bar.value = part;
            if (part === 1) job.said.textContent = 'Checking';
        });
    }
    el('sound-files').addEventListener('change', function () { take(this.files); this.value = ''; });
    var drop = el('sound-drop');
    ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(function (name) {
        drop.addEventListener(name, function (e) {
            e.preventDefault();
            drop.classList.toggle('drag-over', name === 'dragenter' || name === 'dragover');
            if (name === 'drop' && e.dataTransfer) take(e.dataTransfer.files);
        });
    });

    // ── Playing ──
    var audio = new Audio(), playing = null;
    function showPlay(row, on) {
        if (!row) return;
        var button = row.querySelector('.sound-play');
        button.textContent = on ? '\u275A\u275A' : '\u25B6';
        button.setAttribute('aria-label', on ? 'Pause' : 'Play');
    }
    ['pause', 'ended'].forEach(function (name) { audio.addEventListener(name, function () { showPlay(playing, false); }); });
    audio.addEventListener('playing', function () { showPlay(playing, true); });
    audio.addEventListener('error', function () { if (playing) { showPlay(playing, false); say('That song could not be played.'); } });
    function play(row) {
        if (row === playing && !audio.paused) return audio.pause();
        if (row !== playing) { showPlay(playing, false); playing = row; audio.src = row.getAttribute('data-src'); }
        var started = audio.play();
        if (started) started.catch(function () {});
    }

    // ── The list ──
    list.addEventListener('input', edited);
    list.addEventListener('click', function (e) {
        var button = e.target.closest('button');
        if (!button) return;
        var row = button.closest('tr');
        if (button.classList.contains('sound-play')) return play(row);
        if (button.classList.contains('sound-up') && row.previousElementSibling) {
            list.insertBefore(row, row.previousElementSibling); edited(); button.focus();
        }
        if (button.classList.contains('sound-down') && row.nextElementSibling) {
            list.insertBefore(row.nextElementSibling, row); edited(); button.focus();
        }
        if (button.classList.contains('sound-remove')) {
            var title = row.querySelector('.sound-title').value || 'this song';
            if (!window.confirm('Remove "' + title + '"? Its file is deleted too. This cannot be undone.')) return;
            send({ action: 'remove', id: row.getAttribute('data-id') }, function (answer) {
                if (!answer.ok) return say(answer.error);
                if (row === playing) { audio.pause(); playing = null; }
                row.remove();
                showList();
                say('Removed.' + (changed ? ' Your other changes are not saved yet.' : ''));
            });
        }
    });
    el('sound-save').addEventListener('click', function () {
        var rows = Array.prototype.map.call(list.children, function (row) {
            return { id: row.getAttribute('data-id'), title: row.querySelector('.sound-title').value, artist: row.querySelector('.sound-artist').value };
        });
        say('Saving');
        send({ action: 'save', songs: JSON.stringify(rows) }, function (answer) {
            if (answer.ok) changed = false;
            say(answer.ok ? 'Saved.' : answer.error);
        });
    });
    window.addEventListener('beforeunload', function (e) { if (changed || busy) e.preventDefault(); });
})();
// ===== SNAPSMACK EOF =====
