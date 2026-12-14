// grab settings from game.php if they exist, otherwise fall back to defaults
const cfg = Object.assign(
  {
    mode: "reindeer",
    gridSize: 4,
    imageUrl: "assets/images/reindeer.png"
  },
  window.REINDEER_CONFIG || {}
);

// main state for the puzzle and round
let board = [];
let gridSize = Number(cfg.gridSize) || 4;
let mode = cfg.mode || "reindeer";
let imageUrl = cfg.imageUrl || "assets/images/reindeer.png";
let matchId = null;
let movesHistory = [];
let elapsedSec = 0;
let remainingSec = 0;
let timerId = null;
let gameOver = false;

// time limits for polar express mode based on board size
function getSpeedLimit(size) {
  const times = { 3: 60, 4: 120, 6: 240, 8: 360, 10: 480 };
  return times[size] || 180;
}

// 1 up to n*n - 1 with 0 as the empty tile at the end
function getSolvedBoard(size) {
  const total = size * size;
  const solved = [];
  for (let i = 1; i < total; i++) {
    solved.push(i);
  }
  solved.push(0);
  return solved;
}

// get valid neighbors (up, down, left, right) around an index
function getNeighbors(index, size) {
  const row = Math.floor(index / size);
  const col = index % size;
  const neighbors = [];

  if (row > 0) neighbors.push((row - 1) * size + col);
  if (row < size - 1) neighbors.push((row + 1) * size + col);
  if (col > 0) neighbors.push(row * size + (col - 1));
  if (col < size - 1) neighbors.push(row * size + (col + 1));

  return neighbors;
}

// check if every tile is in its solved spot
function isSolved(currentBoard, size) {
  const solved = getSolvedBoard(size);
  if (currentBoard.length !== solved.length) return false;

  for (let i = 0; i < solved.length; i++) {
    if (Number(currentBoard[i]) !== solved[i]) return false;
  }
  return true;
}

// shuffle by doing legal moves from the solved board so solo rounds stay solvable
function makeSolvableBoard(size) {
  const nextBoard = getSolvedBoard(size);
  const steps = Math.min(250, size * size * 8);
  let emptyIdx = nextBoard.indexOf(0);
  let lastEmptyIdx = -1;

  for (let i = 0; i < steps; i++) {
    // skip the spot 0 just came from so it does not just bounce back
    const choices = getNeighbors(emptyIdx, size).filter((idx) => idx !== lastEmptyIdx);
    const pick = choices[Math.floor(Math.random() * choices.length)];

    nextBoard[emptyIdx] = nextBoard[pick];
    nextBoard[pick] = 0;
    lastEmptyIdx = emptyIdx;
    emptyIdx = pick;
  }

  return isSolved(nextBoard, size) ? makeSolvableBoard(size) : nextBoard;
}

// tile can only move if it touches the empty space
function canSlideTile(tileIndex, emptyIndex, size) {
  return getNeighbors(emptyIndex, size).includes(tileIndex);
}

// percentage of numbered tiles sitting in their right spot
function getProgressPercent(currentBoard, size) {
  const total = size * size;
  let correct = 0;
  for (let i = 0; i < total - 1; i++) {
    if (Number(currentBoard[i]) === i + 1) correct++;
  }
  return Math.round((correct / (total - 1)) * 100);
}

// format seconds into m:ss
function formatClock(sec) {
  const mins = Math.floor(sec / 60);
  const left = sec % 60;
  return `${mins}:${String(left).padStart(2, "0")}`;
}

// start timer for the current mode
function startRoundTimer() {
  clearInterval(timerId);
  elapsedSec = 0;
  // only polar express counts down
  remainingSec = mode === "polar_express" ? getSpeedLimit(gridSize) : 0;
  updateHud();

  timerId = setInterval(() => {
    if (gameOver) return;

    elapsedSec++;

    if (mode === "polar_express") {
      remainingSec = Math.max(0, remainingSec - 1);
      updateHud();

      if (remainingSec <= 0) {
        gameOver = true;
        clearInterval(timerId);
        renderBoard();
        setStatusMessage("time is up on the polar express, try another round");
      }
    } else {
      updateHud();
    }
  }, 1000);
}

// update status text if the element is on the page
function setStatusMessage(msg) {
  const statusEl = document.getElementById("match-status");
  if (statusEl) {
    statusEl.textContent = msg;
  }
}

// update moves, timer, and progress on screen
function updateHud() {
  const movesEl = document.getElementById("moves-count");
  const timerEl = document.getElementById("timer-count");
  const timerLabelEl = document.getElementById("timer-label");
  const progressEl = document.getElementById("progress-count");

  if (movesEl) {
    movesEl.textContent = String(movesHistory.length);
  }

  if (timerEl) {
    if (mode === "polar_express") {
      if (timerLabelEl) timerLabelEl.textContent = "time left";
      timerEl.textContent = formatClock(remainingSec);
    } else if (mode === "gingerbread") {
      // gingerbread is about fewest moves so no countdown here
      if (timerLabelEl) timerLabelEl.textContent = "timer";
      timerEl.textContent = "no limit";
    } else {
      if (timerLabelEl) timerLabelEl.textContent = "time";
      timerEl.textContent = formatClock(elapsedSec);
    }
  }

  if (progressEl) {
    progressEl.textContent = `${getProgressPercent(board, gridSize)}%`;
  }
}

// crop the winter image so each tile shows its slice of the picture
function setTilePictureSlice(btn, tileValue, size) {
  const solvedIdx = tileValue - 1;
  const row = Math.floor(solvedIdx / size);
  const col = solvedIdx % size;
  const xPos = size > 1 ? (col / (size - 1)) * 100 : 0;
  const yPos = size > 1 ? (row / (size - 1)) * 100 : 0;

  btn.style.backgroundImage = `url("${imageUrl}")`;
  btn.style.backgroundSize = `${size * 100}% ${size * 100}%`;
  btn.style.backgroundPosition = `${xPos}% ${yPos}%`;
  btn.style.backgroundRepeat = "no-repeat";
}

// draw the puzzle tiles inside puzzle-board
function renderBoard() {
  const boardEl = document.getElementById("puzzle-board");
  if (!boardEl) return;

  boardEl.innerHTML = "";
  boardEl.style.display = "grid";
  boardEl.style.gridTemplateColumns = `repeat(${gridSize}, minmax(0, 1fr))`;
  // keep every row equal height inside the square board
  boardEl.style.gridTemplateRows = `repeat(${gridSize}, minmax(0, 1fr))`;
  // smaller gap on big boards so tiles still have room
  boardEl.style.gap = gridSize >= 8 ? "3px" : "6px";

  const emptyIdx = board.indexOf(0);

  board.forEach((val, idx) => {
    const tileBtn = document.createElement("button");
    tileBtn.type = "button";
    tileBtn.className = val === 0 ? "puzzle-tile empty-tile" : "puzzle-tile";

    if (val === 0) {
      tileBtn.disabled = true;
      tileBtn.setAttribute("aria-label", "empty space");
    } else {
      setTilePictureSlice(tileBtn, val, gridSize);
      const canMove = !gameOver && canSlideTile(idx, emptyIdx, gridSize);
      tileBtn.disabled = !canMove;
      tileBtn.setAttribute("aria-label", `tile ${val}`);

      // number badge so players can see the order over the picture
      const numTag = document.createElement("span");
      numTag.className = "tile-number";
      numTag.textContent = String(val);
      tileBtn.appendChild(numTag);

      tileBtn.addEventListener("click", () => handleTileClick(idx));
    }

    boardEl.appendChild(tileBtn);
  });
}

// slide tile into empty slot, save move, and check for a win
async function handleTileClick(tileIndex) {
  if (gameOver) return;

  const emptyIndex = board.indexOf(0);
  if (emptyIndex === -1 || !canSlideTile(tileIndex, emptyIndex, gridSize)) return;

  board[emptyIndex] = board[tileIndex];
  board[tileIndex] = 0;

  // save index before swap so submitwin.php can replay the moves
  movesHistory.push(tileIndex);
  updateHud();
  renderBoard();

  if (matchId) {
    fetch("match.php", {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        action: "progress",
        match_id: matchId,
        moves: movesHistory.length,
        progress: getProgressPercent(board, gridSize)
      })
    }).catch(() => {});
  }

  if (isSolved(board, gridSize)) {
    gameOver = true;
    clearInterval(timerId);
    renderBoard();
    await sendWinResult();
  }
}

// send moves and time to submitwin.php to verify the win
async function sendWinResult() {
  if (!matchId) {
    setStatusMessage(
      `nice solve! finished in ${movesHistory.length} moves (${formatClock(elapsedSec)})`
    );
    return;
  }

  const res = await fetch("submitwin.php", {
    method: "POST",
    credentials: "same-origin",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({
      match_id: matchId,
      moves: movesHistory,
      elapsed_sec: elapsedSec
    })
  });

  const data = await res.json().catch(() => ({}));

  if (data.accepted) {
    setStatusMessage(
      `win confirmed! moves: ${data.winning_moves}, time: ${formatClock(data.winning_time)}, story chapter ${data.unlocked_chapter} unlocked`
    );
  } else {
    setStatusMessage(data.reason || data.error || "could not verify win");
  }
}

// start a solo board when testing alone or when no opponent is waiting
function startSoloRound(message) {
  matchId = null;
  board = makeSolvableBoard(gridSize);
  movesHistory = [];
  gameOver = false;
  setStatusMessage(message);
  startRoundTimer();
  renderBoard();
}

// queue up with match.php or fall back to a solo board
async function startGame() {
  setStatusMessage("checking for a match...");

  const queueRes = await fetch("match.php", {
    method: "POST",
    credentials: "same-origin",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({
      action: "queue",
      mode: mode,
      grid_size: gridSize
    })
  });

  const queueData = await queueRes.json().catch(() => ({}));

  if (!queueRes.ok || queueData.status === "queued") {
    startSoloRound("no other player waiting right now, playing a solo round");
    return;
  }

  matchId = Number(queueData.match_id);

  const stateRes = await fetch(
    `match.php?action=state&match_id=${encodeURIComponent(matchId)}`,
    { credentials: "same-origin" }
  );
  const stateData = await stateRes.json().catch(() => ({}));

  if (stateData.match && Array.isArray(stateData.match.board)) {
    board = stateData.match.board.map(Number);
    gridSize = Number(stateData.match.grid_size) || gridSize;
    mode = stateData.match.mode || mode;
    movesHistory = [];
    gameOver = false;
    setStatusMessage(`match #${matchId} started, good luck`);
    startRoundTimer();
    renderBoard();
  } else {
    startSoloRound("starting puzzle board...");
  }
}

document.addEventListener("DOMContentLoaded", () => {
  updateHud();

  const startBtn = document.getElementById("start-match-btn");
  if (startBtn) {
    startBtn.addEventListener("click", startGame);
  }
});