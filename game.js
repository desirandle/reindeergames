'use strict';

// ========== 1. SHARED PAGE HELPERS ==========
// Update elements only when their values change to avoid idle flickering.
const $ = id => document.getElementById(id);
function setText(id, value) {
    const element = $(id);
    const text = String(value);
    if (element.textContent !== text) element.textContent = text;
}
const themeNames = {light: 'Light', dark: 'Dark', red: 'Red Gift', gold: 'Champion’s Gold'};
function setDisabled(element, disabled) {
    if (element.disabled !== disabled) element.disabled = disabled;
}
function setHidden(element, hidden) {
    if (element.hidden !== hidden) element.hidden = hidden;
}
// Send the action and session token to PHP; the server returns JSON.
function requestApi(token, payload) {
    return fetch('api.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({...payload, token: token}),
        cache: 'no-store'
    });
}
// Apply the server-approved theme. Gold must remain verified.
function applyTheme(progress) {
    const theme = progress?.theme || 'dark';
    if (!document.body.classList.contains('theme-' + theme)) {
        document.body.classList.remove('theme-light', 'theme-dark', 'theme-red', 'theme-gold');
        document.body.classList.add('theme-' + theme);
    }
    setText('theme-switch', 'Theme: ' + themeNames[theme]);
}
function hideUnverifiedGold() {
    if (document.body.classList.contains('theme-gold')) {
        applyTheme({theme: 'dark'});
    }
}

// ========== 2. RANKINGS PAGE ==========
// Check theme eligibility without refreshing the leaderboard.
function initRankings() {
    const data = JSON.parse($('theme-data').textContent);
    let busy = false;
    let checking = false;
    let requestNumber = 0;
    applyTheme(data.progress);
    setDisabled($('theme-switch'), !data.progress);
    async function refreshTheme(action) {
        const quiet = action === 'progress';
        if (busy || (quiet && checking)) return;
        const request = ++requestNumber;
        if (quiet) checking = true;
        else {
            busy = true;
            setDisabled($('theme-switch'), true);
        }
        try {
            const response = await requestApi(data.token, {action: action});
            if (request !== requestNumber) return;
            if (response.status === 401) { location.href = 'login.php'; return; }
            const result = await response.json();
            if (request !== requestNumber) return;
            if (!response.ok) throw new Error(result.error || 'Theme unavailable.');
            applyTheme(result.progress);
            setHidden($('theme-status'), true);
            setDisabled($('theme-switch'), false);
        } catch (error) {
            if (request !== requestNumber) return;
            hideUnverifiedGold();
            setText('theme-status', 'Cannot verify saved themes. Reconnecting…');
            setHidden($('theme-status'), false);
        } finally {
            if (quiet) checking = false;
            else { busy = false; setDisabled($('theme-switch'), false); }
        }
    }
    $('theme-switch').addEventListener('click', () => refreshTheme('theme'));
    setInterval(() => refreshTheme('progress'), 5000);
}

// ========== 3. PLAY PAGE ==========
// Game controls, board, clock, and local practice.
function initGame() {
    // 3.1. Page controls and the current round.
    const data = JSON.parse($('game-data').textContent);
    const modes = {reindeer: 'Santa’s Reindeer Team', polar_express: 'Polar Express Relay', gingerbread: 'Gingerbread House'};
    let state = null, progress = data.progress, busy = false, offline = false, connectionDown = false;
    let polling = false, requestNumber = 0, themeChanging = false, themeVersion = 0;
    let badgeKey = progress ? JSON.stringify(progress.badges) : null;
    let clockOffset = 0, hintTile = null, lastFinish = '', localRoute = [], localInitial = null;
    let lastPlayable = false, resultTimer = null;
    let soundOn = false, audio = null, musicBeat = 0, nextBeat = 0;
    const setup = $('setup-form');
    const board = $('board');

    function message(text) {
        setText('game-message', text);
        $('game-message').classList.toggle('error', connectionDown && !offline);
    }
    function active() { return state && ['waiting', 'active'].includes(state.status) && state.outcome === 'pending'; }
    function playable() {
        return active() && (!connectionDown || offline) && state.status === 'active' && !state.finished && Date.now() + clockOffset >= state.started && (!state.deadline || Date.now() + clockOffset < state.deadline);
    }
    function settings(kind) {
        return {action: 'start', kind, mode: setup.elements.mode.value, size: Number(setup.elements.grid_size.value),
            assisted: $('assisted').value === '1'};
    }

    // 3.2. Server requests and connection recovery.
    // Practice stays playable if saving fails. Ranked and story rounds stay on the server.
    function connectionError(payload, text) {
        connectionDown = true;
        hideUnverifiedGold();
        if (state?.kind === 'practice' && active() && !offline && Array.isArray(state.recovery) && Array.isArray(state.startBoard) && Array.isArray(state.startPath)) {
            offline = true;
            localRoute = state.recovery.slice();
            localInitial = {board: state.startBoard.slice(), route: state.startPath.slice(), limit: data.roundLimits[state.size]};
            state.started -= clockOffset;
            if (state.deadline) state.deadline -= clockOffset;
            state.now = Date.now();
            state.id = 'local-' + Date.now();
            clockOffset = 0;
            if (payload.action === 'reset') resetLocal();
            else { render(); if (payload.action === 'move') move(payload.tile, true); }
            message('Practice continues locally. Results and rewards will not be saved. ' + text);
        } else if (state?.kind === 'practice' && active() && !offline) {
            const options = {kind: 'practice', mode: state.mode, size: state.size, assisted: state.assisted};
            offline = true;
            localStart(options);
            message('The old practice board could not be recovered. A new practice round started; results will not be saved. ' + text);
        } else if (payload.action === 'start' && payload.kind === 'practice' && !active()) {
            offline = true;
            localStart(payload);
            message('Practice is available. Results will not be saved. ' + text);
        } else if (active() && !offline) {
            message(text + ' Reconnect to resume your saved round.');
        } else if (!offline) {
            message(text + ' You can still choose Practice.');
        }
    }

    // Send only player actions. The server owns ranked boards, time and results.
    async function send(payload, quiet = false) {
        if (busy || (quiet && polling)) return;
        const request = ++requestNumber;
        const themeAtRequest = themeVersion;
        if (quiet) polling = true;
        else {
            busy = true;
            updateControls();
        }
        try {
            const response = await requestApi(data.token, payload);
            if (request !== requestNumber) return;
            if (response.status === 401) { location.href = 'login.php'; return; }
            const result = await response.json();
            if (request !== requestNumber) return;
            if (!response.ok) {
                if (result.offline && payload.action === 'progress') { hideUnverifiedGold(); return; }
                if (result.offline) {
                    connectionError(payload, result.detail || result.error || 'Could not save the update.');
                } else message(result.error || 'Request rejected.');
                return;
            }
            const wasDisconnected = connectionDown;
            connectionDown = false;
            if (result.state || payload.action === 'resume') offline = false;
            if (result.progress) {
                if (themeChanging || themeAtRequest !== themeVersion) result.progress.theme = progress?.theme || result.progress.theme;
                progress = result.progress;
                showProgress();
            }
            if (result.state) {
                const before = state;
                state = result.state;
                if (payload.action === 'resume' && state.kind !== 'story') {
                    setup.elements.mode.value = state.mode;
                    setup.elements.grid_size.value = String(state.size);
                    $('assisted').value = state.assisted ? '1' : '0';
                }
                clockOffset = state.now - Date.now();
                const boardChanged = !before || before.id !== state.id || before.moves !== state.moves || payload.action === 'reset';
                if (boardChanged) {
                    hintTile = null;
                    if (payload.action === 'move' && state.moves > (before?.moves ?? 0)) tone(540, .06);
                }
                if (result.hint) {
                    hintTile = result.hint.tile;
                    setText('hint-text', result.hint.optimal ? 'Optimal next action · ' + result.hint.upper + ' actions remaining.' : 'Recommended recovery move · a valid route of ' + result.hint.upper + ' actions or fewer.');
                } else if (boardChanged) showEstimate();
                // Ignore unchanged background snapshots. The timer updates separately.
                const statusChanged = !before || before.status !== state.status || before.outcome !== state.outcome;
                const opponentChanged = !before || JSON.stringify(before.opponent) !== JSON.stringify(state.opponent);
                if (!quiet || boardChanged || statusChanged || opponentChanged || wasDisconnected) render();
                if (state.kind === 'ranked' && state.status === 'finished') showStatus();
                else if (result.message) message(result.message);
                else if (!quiet || statusChanged || wasDisconnected) showStatus();
                if (payload.action === 'start' && state.kind === 'story') {
                    $('preview-heading').focus({preventScroll: true});
                    $('preview-heading').scrollIntoView({block: 'start'});
                }
                if (payload.action === 'leave' && !(state.kind === 'ranked' && state.status === 'finished')) {
                    state = null;
                    hintTile = null;
                    render();
                    message('You left the round.');
                }
            } else if (payload.action === 'resume') {
                state = null;
                hintTile = null;
                render();
                message('Ready to play.');
            }
        } catch (error) {
            if (request !== requestNumber) return;
            if (payload.action === 'progress') { hideUnverifiedGold(); return; }
            connectionError(payload, 'Could not reach the game server.');
        } finally {
            if (quiet) polling = false;
            else busy = false;
            updateControls();
        }
    }

    // 3.3. Board rendering and round status.
    // Show the actual picture tile at its current board position.
    function render() {
        if (!state) {
            // Keep the idle picture in place between server checks.
            delete board.dataset.round;
            delete board.dataset.countdown;
            delete board.dataset.result;
            delete board.dataset.outcome;
            board.classList.remove('celebrate');
            const pictures = {reindeer: 'reindeer.png', polar_express: 'aurora.png', gingerbread: 'gingerbread.png'};
            const picture = 'assets/images/' + pictures[setup.elements.mode.value];
            let image = board.querySelector('.idle-picture');
            if (!image) {
                board.replaceChildren();
                image = document.createElement('img');
                image.className = 'idle-picture';
                image.alt = 'Selected puzzle picture';
                board.append(image);
            }
            if (image.getAttribute('src') !== picture) image.src = picture;
            setText('mode-tag', 'Ready'); setText('round-label', 'Start a game to shuffle your board.');
            setText('board-title', 'Choose a challenge'); setText('size-label', setup.elements.grid_size.value + ' × ' + setup.elements.grid_size.value + ' grid');
            setText('moves', '0'); setText('opponent', '—'); setText('opponent-progress', ''); setText('timer', '0:00');
            setText('time-label', 'Time');
            $('timer').classList.remove('urgent');
            setText('hint-text', 'Click a tile in the blank’s row or column. A chain slide counts as one move.');
            updateControls(); return;
        }
        const n = state.size;
        board.style.setProperty('--grid', n);
        const roundKey = String(state.id) + ':' + n + ':' + state.picture;
        if (board.dataset.round !== roundKey || !board.querySelector('.puzzle-tile')) {
            board.dataset.round = roundKey;
            board.replaceChildren();
            for (let tile = 1; tile < n * n; tile++) {
                const el = document.createElement('button');
                el.type = 'button'; el.className = 'puzzle-tile'; el.dataset.tile = tile;
                el.setAttribute('aria-label', 'Tile ' + tile);
                el.style.backgroundImage = `url("assets/images/${state.picture}")`;
                el.style.backgroundSize = `${n * 100}% ${n * 100}%`;
                el.style.backgroundPosition = `${(tile - 1) % n * 100 / (n - 1)}% ${Math.floor((tile - 1) / n) * 100 / (n - 1)}%`;
                const label = document.createElement('span'); label.textContent = tile; el.append(label);
                el.addEventListener('click', () => move(state.board.indexOf(tile)));
                board.append(el);
            }
        }
        const legal = legalTiles(state.board, n);
        for (const el of board.querySelectorAll('.puzzle-tile')) {
            const index = state.board.indexOf(Number(el.dataset.tile));
            el.style.setProperty('--x', index % n); el.style.setProperty('--y', Math.floor(index / n));
            el.classList.toggle('hinted', index === hintTile);
            el.classList.toggle('legal', legal.includes(index));
        }
        setText('mode-tag', state.kind === 'story' ? 'Chapter ' + state.chapter : (state.kind === 'ranked' ? 'Ranked' : 'Practice'));
        let roundLabel = state.assisted ? 'Hints allowed' : 'Unassisted';
        if (state.moveLimit) roundLabel += ` · ${state.moveLimit} moves or fewer`;
        if (state.chapter === 3 || state.chapter === 4) roundLabel += ' · Beat the countdown';
        setText('round-label', roundLabel);
        setText('size-label', `${n} × ${n} grid`);
        setText('board-title', modes[state.mode]);
        setText('moves', state.moves);
        setText('opponent', state.opponent ? state.opponent.name : state.status === 'waiting' ? 'Waiting' : '—');
        setText('opponent-progress', state.opponent ? `${state.opponent.moves} actions · ${state.opponent.correct}/${n*n-1} tiles in place${state.opponent.finished ? ' · Finished' : ''}${state.opponent.outcome === 'abandoned' ? ' · Left' : ''}` : '');
        updateClock(); updateControls();
    }
    function showEstimate() {
        if (!state) return;
        setText('hint-text', state.finished ? 'Puzzle solved.' : state.lower === state.upper ? `Optimal distance: ${state.lower} actions.` : `Estimated distance: at least ${state.lower} actions. Known recovery: ${state.upper}.`);
    }
    function showStatus() {
        if (!state) return;
        if (state.status === 'waiting') message('Waiting for an opponent with the same settings.');
        else if (state.status === 'cancelled') message('Round cancelled. Start another puzzle.');
        else if (state.status === 'finished') {
            const labels = {win: 'Victory! Your ranked win was saved.', loss: 'Your opponent won. Your match was recorded.', draw: 'No winner. The match was recorded.', complete: state.kind === 'story' ? 'Chapter complete! Your progress is saved.' : offline ? 'Puzzle complete! This practice result was not saved.' : 'Puzzle complete! Your reward was saved.', failed: 'Challenge missed. Try again.', abandoned: 'You left the match.'};
            let label = labels[state.outcome] || 'Round finished.';
            if (state.outcome === 'win' && state.opponent?.outcome === 'abandoned') label = 'Victory! Your opponent forfeited. Your ranked win was saved.';
            if (state.kind === 'ranked' && state.outcome === 'abandoned') label = 'Defeat. You forfeited the match.';
            message(label + (state.finished ? ` ${state.moves} moves · ${(state.elapsed/1000).toFixed(2)} seconds.` : ''));
            if (state.kind === 'ranked') showMatchResult();
            if (['win','complete'].includes(state.outcome) && lastFinish !== String(state.id)) { lastFinish = String(state.id); celebrate(); }
        } else if (state.finished) message('Puzzle solved! Waiting for the opponent’s result.');
        else if (state.outcome === 'abandoned') message('You left the match.');
        else message('Slide a tile in the blank’s row or column.');
    }
    // Keep the result on the board for five seconds, then return to setup.
    function showMatchResult() {
        if (resultTimer !== null) return;
        const outcome = state.outcome;
        board.dataset.result = outcome === 'win' ? 'VICTORY!' : outcome === 'draw' ? 'DRAW' : 'DEFEAT...';
        board.dataset.outcome = outcome;
        resultTimer = setTimeout(() => {
            resultTimer = null;
            state = null;
            hintTile = null;
            render();
            message('Ready for another match.');
        }, 5000);
        updateControls();
    }
    // 3.4. Buttons, hint limits and locked chapters.
    function updateControls() {
        const running = !!active() || resultTimer !== null;
        const playing = !!playable();
        lastPlayable = playing;
        const ranked = state?.kind === 'ranked';
        setup.querySelectorAll('button, input, select').forEach(el => {
            setDisabled(el, busy || running);
        });

        // Show only controls that apply to the current round.
        const showHint = running && state.status === 'active' && !state.finished;
        const hasMagic = offline || (progress && progress.magic > 0);
        setHidden($('hint'), !showHint);
        setDisabled($('hint'), busy || !playing || !showHint || !state.assisted || state.hints >= 3 || !hasMagic);
        let hintLabel = 'Magic hint';
        if (showHint) {
            if (!state.assisted) hintLabel = 'Hints disabled';
            else if (state.hints >= 3) hintLabel = 'Magic hint (0 left)';
            else if (!hasMagic) hintLabel = 'Hint · need magic';
            else hintLabel = `Magic hint (${Math.max(0,3-state.hints)} left)`;
        }
        setText('hint', hintLabel);
        const canReset = !!state && !ranked && (state.status === 'active' || (state.status === 'finished' && state.outcome === 'failed'));
        setHidden($('reset'), !canReset);
        setDisabled($('reset'), busy || !canReset || (connectionDown && !offline && state.kind !== 'practice'));
        setHidden($('leave'), !state || resultTimer !== null);
        setDisabled($('leave'), busy || !state || resultTimer !== null);
        setText('leave', state?.status === 'waiting' ? 'Cancel search' : ranked ? 'Leave match' : 'Leave puzzle');
        setHidden($('opponent-stat'), !ranked);
        setHidden($('opponent-progress'), !ranked || !state.opponent);
        board.querySelectorAll('.puzzle-tile').forEach(el => setDisabled(el, busy || !playing));

        // Locked chapters are labels, not inactive buttons.
        for (const button of document.querySelectorAll('.story-start')) {
            const chapter = Number(button.dataset.chapter);
            const unlocked = !!progress && progress.chapter >= chapter;
            const complete = unlocked && progress.chapter > chapter;
            setHidden(button, !unlocked);
            setDisabled(button, busy || running || !unlocked);
            const label = complete ? 'Replay' : 'Play chapter';
            if (button.textContent !== label) button.textContent = label;
            setText('chapter-state-' + chapter, complete ? 'Completed' : unlocked ? 'Available' : 'Locked');
        }
        setHidden($('reconnect'), !connectionDown || offline || !active());
        setDisabled($('reconnect'), busy);
    }
    // 3.5. Saved stats, badge guide, theme and story progress.
    function showProgress() {
        if (!progress) return;
        applyTheme(progress);
        setText('player-title', progress.title); setText('player-wins', progress.wins);
        setText('player-played', progress.played); setText('magic-balance', `${progress.magic} / 5`);
        const nextBadges = JSON.stringify(progress.badges);
        if (badgeKey !== nextBadges) {
            badgeKey = nextBadges;
            $('badges').replaceChildren();
            if (!progress.badges.length) setText('badges', 'No rewards yet.');
            for (const name of progress.badges) {
                const badge = document.createElement('span');
                badge.textContent = '✦ ' + name;
                $('badges').append(badge);
            }
        }
        for (const badge of document.querySelectorAll('[data-badge]')) {
            const earned = progress.badges.includes(badge.dataset.badge);
            badge.classList.toggle('earned', earned);
            const status = badge.querySelector('.badge-status');
            if (status.textContent !== (earned ? 'Earned' : 'Locked')) status.textContent = earned ? 'Earned' : 'Locked';
        }
        setText('story-count', Math.max(0, Math.min(5, progress.chapter - 1)) + ' / 5 complete');
        updateControls();
    }
    // Display the server clock without redrawing the board.
    function updateClock() {
        if (!state) return;
        const now = connectionDown && !offline ? state.now : Date.now() + clockOffset;
        if (state.status === 'waiting') {
            board.dataset.countdown = 'Waiting';
            setText('time-label', 'Time');
            setText('timer', '—');
            return;
        }
        if (state.status === 'active' && now < state.started) {
            const seconds = Math.ceil((state.started - now) / 1000);
            if (board.dataset.countdown !== String(seconds)) board.dataset.countdown = seconds;
            setText('time-label', 'Starting in');
            setText('timer', seconds);
            $('timer').classList.remove('urgent');
            return;
        }
        delete board.dataset.countdown;
        const countdown = !!state.deadline;
        setText('time-label', countdown ? 'Time left' : 'Time');
        let ms = state.finished ? state.elapsed : Math.max(0, now-state.started);
        if (state.status !== 'active' && !state.finished) ms = Math.max(0, Math.min(state.now-state.started, state.deadline ? state.deadline-state.started : Infinity));
        if (countdown) ms = Math.max(0, state.deadline - state.started - ms);
        const seconds = countdown ? Math.ceil(ms/1000) : Math.floor(ms/1000);
        setText('timer', Math.floor(seconds/60) + ':' + String(seconds%60).padStart(2,'0'));
        $('timer').classList.toggle('urgent', !!countdown && seconds <= 20 && active());
        if (offline && active() && state.deadline && now >= state.deadline) { state.status = 'finished'; state.outcome = 'failed'; state.now = now; render(); showStatus(); }
        else if (!!playable() !== lastPlayable) updateControls();
    }

    // 3.6. Local puzzle rules and fallback practice.
    // Local practice uses the same legal chain action, but never writes a record.
    function goal(size) {
        const result = [];
        for (let tile = 1; tile < size * size; tile++) result.push(tile);
        result.push(0);
        return result;
    }
    function legalTiles(tiles, size) {
        const blank = tiles.indexOf(0);
        const legal = [];
        for (let index = 0; index < tiles.length; index++) {
            const sameRow = Math.floor(index / size) === Math.floor(blank / size);
            const sameColumn = index % size === blank % size;
            if (index !== blank && (sameRow || sameColumn)) legal.push(index);
        }
        return legal;
    }
    function slide(tiles, size, tile) {
        if (!legalTiles(tiles, size).includes(tile)) return null;
        const next = tiles.slice();
        const blank = next.indexOf(0);
        const sameRow = Math.floor(tile / size) === Math.floor(blank / size);
        let step = sameRow ? 1 : size;
        if (tile < blank) step = -step;
        for (let index = blank; index !== tile; index += step) {
            next[index] = next[index + step];
        }
        next[tile] = 0;
        return next;
    }
    function lowerBound(tiles, size) {
        let horizontal = 0;
        let vertical = 0;
        for (let index = 0; index < tiles.length; index++) {
            const tile = tiles[index];
            if (tile === 0) continue;
            const target = tile - 1;
            horizontal += Math.abs(index % size - target % size);
            vertical += Math.abs(Math.floor(index / size) - Math.floor(target / size));
        }
        return Math.ceil(horizontal / (size - 1)) + Math.ceil(vertical / (size - 1));
    }
    function cleanRoute(tiles, size, path) {
        let route = [];
        const seen = new Map([[tiles.join(','), 0]]);
        for (const tile of path) {
            tiles = slide(tiles, size, tile);
            const key = tiles.join(',');
            if (seen.has(key)) {
                const length = seen.get(key);
                route = route.slice(0, length);
                for (const [previous, index] of seen) {
                    if (index > length) seen.delete(previous);
                }
            } else {
                route.push(tile);
                seen.set(key, route.length);
            }
        }
        return route;
    }
    function shuffle(size) {
        let tiles = goal(size);
        const route = [];
        let lastAxis = -1;
        const depth = size * 4;
        for (let move = 0; move < depth; move++) {
            const blank = tiles.indexOf(0);
            const choices = legalTiles(tiles, size).filter(index => {
                const axis = Math.floor(index / size) === Math.floor(blank / size) ? 0 : 1;
                return axis !== lastAxis;
            });
            const tile = choices[Math.floor(Math.random() * choices.length)];
            lastAxis = Math.floor(tile / size) === Math.floor(blank / size) ? 0 : 1;
            tiles = slide(tiles, size, tile);
            route.unshift(blank);
        }
        if (lowerBound(tiles, size) === 0) return shuffle(size);
        return {b: tiles, route: route};
    }
    // Visit-only games never change the database or earn rewards.
    function localStart(settings) {
        if (settings.kind !== 'practice') {
            message('Only practice can continue without MySQL.');
            return;
        }
        const generated = shuffle(settings.size);
        const now = Date.now();
        localRoute = generated.route;
        // Use the same limit as saved practice, even without MySQL.
        const limit = data.roundLimits[settings.size];
        let picture = 'gingerbread.png';
        if (settings.mode === 'reindeer') {
            picture = Math.random() < 0.5 ? 'reindeer.png' : 'village.png';
        } else if (settings.mode === 'polar_express') {
            picture = 'aurora.png';
        }

        state = {
            id: 'local-' + now,
            kind: 'practice', mode: settings.mode, size: settings.size,
            difficulty: 'normal', assisted: settings.assisted,
            picture: picture, status: 'active', board: generated.b,
            started: now + 3000, deadline: limit ? now + 3000 + limit : 0, now: now,
            moves: 0, hints: 0, finished: 0, outcome: 'pending',
            lower: lowerBound(generated.b, settings.size), upper: localRoute.length
        };
        localInitial = {board: generated.b.slice(), route: localRoute.slice(), limit: limit};
        clockOffset = 0;
        hintTile = null;
        showEstimate();
        render();
        message('Practice started. Results and rewards will not be saved until MySQL is available.');
    }
    function move(index, afterFailure = false) {
        if (!playable() || (busy && !afterFailure)) return;
        if (!offline) {
            send({action: 'move', id: state.id, revision: state.revision, tile: index});
            return;
        }
        const next = slide(state.board, state.size, index);
        if (!next) {
            message('Choose a tile in the same row or column as the empty space.');
            return;
        }
        localRoute = cleanRoute(next, state.size, [state.board.indexOf(0), ...localRoute]);
        state.board = next;
        state.moves++;
        hintTile = null;
        state.lower = lowerBound(next, state.size);
        state.upper = localRoute.length;
        if (!state.lower) {
            state.status = 'finished';
            state.outcome = 'complete';
            state.finished = Date.now();
            state.elapsed = state.finished - state.started;
            showStatus();
        }
        showEstimate();
        render();
        tone(540, 0.06);
    }

    // 3.7. Game buttons and keyboard movement.
    setup.addEventListener('submit', event => {
        event.preventDefault();
        if (active() || resultTimer !== null) return;
        const options = settings(event.submitter?.value || 'practice');
        if (offline) { offline = false; state = null; }
        send(options);
    });
    // Update the preview without reloading or animating the page.
    setup.addEventListener('change', () => {
        if (active() || busy || resultTimer !== null) return;
        state = null;
        render();
        message('Ready to play.');
    });
    for (const button of document.querySelectorAll('.story-start')) {
        button.addEventListener('click', () => {
            if (!active() && resultTimer === null) { offline = false; send({action: 'start', kind: 'story', chapter: Number(button.dataset.chapter)}); }
        });
    }
    // Limit hints to three per attempt; saved hints also cost magic.
    $('hint').addEventListener('click', () => {
        if (busy || !playable() || !state.assisted || state.hints >= 3) return;
        if (!offline && (!progress || progress.magic < 1)) return;
        if (!offline) {
            send({action: 'hint', id: state.id, revision: state.revision});
        } else {
            hintTile = localRoute[0];
            state.hints++;
            setText('hint-text', 'Recovery hint · follow the highlighted tile.');
            render();
        }
    });
    // Reset to the starting board instead of generating another shuffle.
    function resetLocal() {
        state.board = localInitial.board.slice();
        localRoute = localInitial.route.slice();
        state.moves = 0;
        state.hints = 0;
        state.finished = 0;
        state.elapsed = 0;
        state.status = 'active';
        state.outcome = 'pending';
        state.started = Date.now() + 3000;
        state.deadline = localInitial.limit ? state.started + localInitial.limit : 0;
        state.now = Date.now();
        state.lower = lowerBound(state.board, state.size);
        state.upper = localRoute.length;
        hintTile = null;
        showEstimate();
        render();
        message('Puzzle reset.');
    }
    $('reset').addEventListener('click', () => {
        if (busy || !state) return;
        if (offline) resetLocal();
        else send({action: 'reset', id: state.id, revision: state.revision});
    });
    $('reconnect').addEventListener('click', () => {
        // Resume a saved round only after the server confirms its state.
        send({action: 'resume'});
    });
    $('leave').addEventListener('click', () => {
        if (!state || resultTimer !== null) return;
        if (connectionDown && !offline) {
            state = null;
            hintTile = null;
            offline = false;
            render();
            message('Saved round is unchanged. Start or resume a round when the connection returns.');
        } else if (offline || !active()) {
            state = null;
            hintTile = null;
            render();
            offline = false;
            message('Ready for another puzzle.');
        } else {
            send({action: 'leave', id: state.id});
        }
    });
    // 3.8. Theme switching. Changes never interrupt the current puzzle.
    $('theme-switch').addEventListener('click', async () => {
        if (themeChanging) return;
        themeChanging = true;
        themeVersion++;
        try {
            const response = await requestApi(data.token, {action: 'theme'});
            if (response.status === 401) { location.href = 'login.php'; return; }
            const result = await response.json();
            if (!response.ok) throw new Error(result.error || 'Theme could not be saved.');
            progress = result.progress;
            $('theme-switch').title = '';
            showProgress();
        } catch (error) {
            // Always allow the two standard themes; locked themes require server verification.
            const current = document.body.classList.contains('theme-light') ? 'light' : 'dark';
            const theme = current === 'light' ? 'dark' : 'light';
            if (progress) progress.theme = theme;
            applyTheme({theme: theme});
            $('theme-switch').title = 'Temporary theme. MySQL could not save the selection.';
        } finally {
            themeChanging = false;
            themeVersion++;
        }
    });
    document.addEventListener('keydown', event => {
        if (!active() || state.status !== 'active' || !['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'].includes(event.key)) return;
        if (event.target.closest?.('input, select, textarea, [contenteditable]') || event.ctrlKey || event.altKey || event.metaKey) return;
        event.preventDefault(); if (!playable()) return;
        const size = state.size, blank = state.board.indexOf(0);
        const direction = {ArrowUp: size, ArrowDown: -size, ArrowLeft: 1, ArrowRight: -1};
        const tile = blank + direction[event.key];
        const distance = Math.abs(Math.floor(tile / size) - Math.floor(blank / size)) + Math.abs(tile % size - blank % size);
        if (tile >= 0 && tile < size * size && distance === 1) move(tile);
    });

    // 3.9. Audio and victory effects.
    function tone(frequency, duration = 0.12, volume = 0.035) {
        if (!soundOn || !audio) return;
        const oscillator = audio.createOscillator();
        const gain = audio.createGain();
        oscillator.type = 'sine';
        oscillator.frequency.value = frequency;
        gain.gain.setValueAtTime(volume, audio.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.001, audio.currentTime + duration);
        oscillator.connect(gain).connect(audio.destination);
        oscillator.start();
        oscillator.stop(audio.currentTime + duration);
    }
    $('sound').addEventListener('click', async () => {
        soundOn = !soundOn;
        if (soundOn) {
            audio ??= new (window.AudioContext || window.webkitAudioContext)();
            await audio.resume();
            tone(660);
        } else if (audio) {
            await audio.suspend();
        }
        setText('sound', soundOn ? 'Sound on' : 'Sound off');
        $('sound').setAttribute('aria-pressed', String(soundOn));
    });
    function celebrate() {
        board.classList.remove('celebrate');
        void board.offsetWidth;
        board.classList.add('celebrate');
        [523, 659, 784, 1047].forEach((frequency, index) => {
            setTimeout(() => tone(frequency, 0.25, 0.07), index * 100);
        });
    }
    setInterval(() => {
        updateClock();
        if (!soundOn || !playable() || Date.now() <= nextBeat) return;
        const urgent = state.deadline && state.deadline - Date.now() - clockOffset < 30000;
        const tune = [392, 494, 587, 494, 440, 523, 659, 523];
        tone(tune[musicBeat++ % tune.length], 0.23, 0.025);
        nextBeat = Date.now() + (urgent ? 230 : 520);
    }, 200);
    // 3.10. Background updates.
    // Poll live matches without disabling buttons or redrawing the idle page.
    setInterval(() => {
        if (!busy && !offline && active() && state.kind !== 'practice' && state.status !== 'waiting') send({action: 'poll', id: state.id}, true);
        else if (!busy && !offline && active() && state.kind === 'practice' && state.deadline && Date.now() + clockOffset >= state.deadline) send({action: 'poll', id: state.id}, true);
    }, 1800);
    // Check the queue sooner so both players see the shared countdown.
    setInterval(() => {
        if (!busy && !offline && state?.status === 'waiting') send({action: 'poll', id: state.id}, true);
    }, 400);
    setInterval(() => {
        if (!busy && !themeChanging && (!active() || state.kind === 'practice')) send({action: 'progress'}, true);
    }, 5000);
    showProgress();
    render();
    send({action: 'resume'});
}

if ($('game-data')) initGame();
else if ($('theme-data')) initRankings();
