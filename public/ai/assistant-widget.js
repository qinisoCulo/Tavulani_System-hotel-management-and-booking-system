(() => {
  'use strict';

  if (window.__tavulaniBasicAssistantLoaded) return;
  window.__tavulaniBasicAssistantLoaded = true;

  const script = document.currentScript ||
    [...document.scripts].reverse().find(item =>
      /assistant-widget\.js(?:\?|$)/i.test(item.src)
    );

  const endpoint = script?.dataset.endpoint ||
    (script?.src
      ? new URL('assistant.php', script.src).href
      : '/hotel-booking/public/ai/assistant.php');

  let csrf = '';
  let role = 'guest';
  let busy = false;
  let recognition = null;
  let voiceOn = true;
  let finalTranscript = '';
  let speechRunId = 0;
  let speechTimer = null;

  const synth = 'speechSynthesis' in window
    ? window.speechSynthesis
    : null;

  const css = `
    #tavulani-basic-launch {
      position:fixed;
      right:22px;
      bottom:22px;
      z-index:99998;
      border:0;
      border-radius:999px;
      padding:13px 18px;
      background:#174ea6;
      color:#fff;
      font:600 14px system-ui,sans-serif;
      cursor:pointer;
      box-shadow:0 8px 28px #0f172a38;
    }

    #tavulani-basic-panel {
      display:none;
      position:fixed;
      right:16px;
      bottom:80px;
      z-index:99999;
      width:min(390px,calc(100vw - 28px));
      height:min(590px,calc(100vh - 108px));
      background:#fff;
      color:#172033;
      border:1px solid #dbe3ef;
      border-radius:17px;
      box-shadow:0 15px 55px #0f172a35;
      overflow:hidden;
      font:14px system-ui,sans-serif;
    }

    #tavulani-basic-panel.is-open {
      display:flex;
      flex-direction:column;
    }

    #tavulani-basic-header {
      padding:14px 15px;
      background:#174ea6;
      color:#fff;
      display:flex;
      align-items:center;
      justify-content:space-between;
      gap:8px;
    }

    #tavulani-basic-header small {
      display:block;
      margin-top:4px;
      opacity:.9;
      max-width:225px;
    }

    #tavulani-basic-header button {
      background:transparent;
      color:#fff;
      border:0;
      cursor:pointer;
      padding:5px;
      font-size:14px;
    }

    #tavulani-basic-intro {
      margin:11px 12px 0;
      padding:10px 11px;
      border-radius:10px;
      background:#eff6ff;
      color:#1e3a5f;
      font-size:12px;
      line-height:1.45;
    }

    #tavulani-basic-log {
      padding:12px;
      overflow:auto;
      flex:1;
      background:#f7f9fc;
      overscroll-behavior:contain;
    }

    .tav-basic-msg {
      white-space:pre-wrap;
      overflow-wrap:anywhere;
      line-height:1.48;
      padding:10px 12px;
      margin:0 0 10px;
      border-radius:12px;
      max-width:94%;
    }

    .tav-basic-user {
      background:#dbeafe;
      margin-left:auto;
    }

    .tav-basic-bot {
      background:#fff;
      border:1px solid #e2e8f0;
      margin-right:auto;
    }

    #tavulani-basic-status {
      padding:7px 12px;
      font-size:11px;
      color:#64748b;
      background:#fff;
      min-height:14px;
    }

    #tavulani-basic-form {
      display:flex;
      gap:6px;
      padding:10px;
      border-top:1px solid #e2e8f0;
      align-items:flex-end;
    }

    #tavulani-basic-input {
      box-sizing:border-box;
      min-width:0;
      flex:1;
      resize:none;
      max-height:100px;
      border:1px solid #cbd5e1;
      border-radius:10px;
      padding:10px;
      font:14px system-ui,sans-serif;
      line-height:1.35;
    }

    #tavulani-basic-form button {
      border:0;
      border-radius:9px;
      padding:10px 11px;
      background:#174ea6;
      color:#fff;
      cursor:pointer;
      white-space:nowrap;
    }

    #tavulani-basic-form button:disabled {
      opacity:.5;
      cursor:default;
    }

    #tavulani-basic-mic {
      background:#0f766e !important;
    }

    @media(max-width:480px) {
      #tavulani-basic-launch {
        right:12px;
        bottom:12px;
      }

      #tavulani-basic-panel {
        right:8px;
        bottom:72px;
        width:calc(100vw - 16px);
      }
    }
  `;

  const style = document.createElement('style');
  style.textContent = css;
  document.head.appendChild(style);

  const launch = document.createElement('button');
  launch.id = 'tavulani-basic-launch';
  launch.type = 'button';
  launch.textContent = '🎙 Talk to Tavulani';
  launch.setAttribute('aria-expanded', 'false');
  launch.setAttribute('aria-controls', 'tavulani-basic-panel');

  const panel = document.createElement('section');
  panel.id = 'tavulani-basic-panel';
  panel.setAttribute('aria-label', 'Tavulani role-aware assistant');

  panel.innerHTML = `
    <div id="tavulani-basic-header">
      <div>
        <strong id="tavulani-basic-title">Tavulani Assistant</strong>
        <small id="tavulani-basic-subtitle">Read-only help</small>
      </div>

      <div>
        <button type="button"
          id="tavulani-basic-voice"
          aria-pressed="true">🔊 Voice on</button>

        <button type="button"
          id="tavulani-basic-close"
          aria-label="Close assistant">✕</button>
      </div>
    </div>

    <div id="tavulani-basic-intro">
      I provide read-only assistance based on your account role.
    </div>

    <div id="tavulani-basic-log" aria-live="polite">
      <div class="tav-basic-msg tav-basic-bot">
        Hello! Ask me about accommodation listings or the statistics
        available for your role.
      </div>
    </div>

    <div id="tavulani-basic-status" role="status">
      Connecting…
    </div>

    <form id="tavulani-basic-form">
      <textarea
        id="tavulani-basic-input"
        rows="2"
        maxlength="500"
        aria-label="Your message"
        placeholder="Type your question…"></textarea>

      <button
        type="button"
        id="tavulani-basic-mic"
        aria-label="Speak"
        title="Speak">🎙</button>

      <button
        type="submit"
        id="tavulani-basic-send">Send</button>
    </form>
  `;

  document.body.append(launch, panel);

  const $ = id => document.getElementById(id);

  const log = $('tavulani-basic-log');
  const input = $('tavulani-basic-input');
  const status = $('tavulani-basic-status');
  const send = $('tavulani-basic-send');
  const mic = $('tavulani-basic-mic');
  const voiceButton = $('tavulani-basic-voice');

  const roleCopy = {
    guest: {
      title: 'Tavulani Assistant',
      subtitle: 'Accommodation names and prices',
      intro: 'I can only list public accommodation names and recorded starting prices. I cannot check availability or handle bookings. Please contact the accommodation manager or Tavulani support/HR for further assistance.',
      placeholder: 'Ask for accommodation names or prices…'
    },

    customer: {
      title: 'Tavulani Assistant',
      subtitle: 'Accommodation names and prices',
      intro: 'I can only list public accommodation names and recorded starting prices. I cannot check availability or handle bookings. Please contact the accommodation manager or Tavulani support/HR for further assistance.',
      placeholder: 'Ask for accommodation names or prices…'
    },

    accommodation_owner: {
      title: 'Tavulani Business Assistant',
      subtitle: 'Your assigned property statistics',
      intro: 'I can report read-only booking statistics for properties linked to your account, including pending, confirmed, completed and cancelled bookings. I cannot change bookings or property settings.',
      placeholder: 'Ask about pending bookings or statistics…'
    },

    accommodation_staff: {
      title: 'Tavulani Staff Assistant',
      subtitle: 'Statistics for assigned properties',
      intro: 'I can report read-only booking statistics for properties assigned to your account. I cannot change bookings, prices, users or property settings.',
      placeholder: 'Ask about pending bookings or statistics…'
    },

    super_admin: {
      title: 'Tavulani Super Admin',
      subtitle: 'System and plan-fee statistics',
      intro: 'I can report system totals and outstanding plan-fee records when dedicated billing data exists. I do not change plans, charge fees, approve properties or modify accounts.',
      placeholder: 'Ask about system statistics or outstanding plan fees…'
    }
  };

  function addMessage(text, who = 'bot') {
    const item = document.createElement('div');

    item.className = 'tav-basic-msg ' +
      (who === 'user' ? 'tav-basic-user' : 'tav-basic-bot');

    item.textContent = String(text);

    log.appendChild(item);
    log.scrollTop = log.scrollHeight;
  }

  function cancelSpeech() {
    speechRunId++;

    if (speechTimer !== null) {
      clearTimeout(speechTimer);
      speechTimer = null;
    }

    if (synth) {
      synth.cancel();
    }
  }

  function splitForSpeech(text) {
    const chunks = [];

    const lines = String(text)
      .replace(/\r/g, '')
      .split(/\n+/)
      .map(line =>
        line.replace(/^\s*(?:[-•*]|\d+[.)])\s*/, '').trim()
      )
      .filter(Boolean);

    for (const originalLine of lines) {
      let line = originalLine;

      while (line.length > 145) {
        const windowText = line.slice(0, 145);
        let cut = -1;

        for (let i = windowText.length - 1; i >= 70; i--) {
          if (
            /[!?;]/.test(windowText[i]) ||
            (
              windowText[i] === '.' &&
              (
                i + 1 === windowText.length ||
                /\s/.test(windowText[i + 1])
              )
            )
          ) {
            cut = i + 1;
            break;
          }
        }

        if (cut < 0) {
          cut = windowText.lastIndexOf(' ');
        }

        if (cut < 25) {
          cut = 145;
        }

        const part = line.slice(0, cut).trim();

        if (part) {
          chunks.push(part);
        }

        line = line.slice(cut).trim();
      }

      if (line) {
        chunks.push(line);
      }
    }

    return chunks;
  }

  function speak(text) {
    if (!voiceOn || !synth || !text) return;

    const runId = ++speechRunId;

    if (speechTimer !== null) {
      clearTimeout(speechTimer);
      speechTimer = null;
    }

    synth.cancel();

    const chunks = splitForSpeech(text);

    if (!chunks.length) return;

    let index = 0;

    function speakNext() {
      speechTimer = null;

      if (
        runId !== speechRunId ||
        !voiceOn ||
        !panel.classList.contains('is-open')
      ) {
        return;
      }

      if (index >= chunks.length) {
        status.textContent =
          'Finished reading. Ready for your next question.';
        return;
      }

      const utterance = new SpeechSynthesisUtterance(chunks[index++]);

      utterance.lang = 'en-ZA';
      utterance.rate = 1.04;
      utterance.pitch = 1;

      try {
        const voices = synth.getVoices();

        const preferred =
          voices.find(v => /^en[-_]ZA$/i.test(v.lang)) ||
          voices.find(v => /^en[-_]GB$/i.test(v.lang)) ||
          voices.find(v => /^en/i.test(v.lang));

        if (preferred) {
          utterance.voice = preferred;
        }
      } catch (_) {}

      let advanced = false;

      const continueQueue = () => {
        if (advanced) return;

        advanced = true;

        if (runId !== speechRunId) return;

        speechTimer = setTimeout(speakNext, 35);
      };

      utterance.onstart = () => {
        if (runId === speechRunId) {
          status.textContent = 'Tavulani is speaking…';
        }
      };

      utterance.onend = continueQueue;

      utterance.onerror = event => {
        if (runId !== speechRunId) return;

        if (
          event.error !== 'interrupted' &&
          event.error !== 'canceled'
        ) {
          status.textContent =
            'Voice playback had a problem; continuing with the reply.';
        }

        continueQueue();
      };

      synth.speak(utterance);

      if (synth.paused) {
        synth.resume();
      }
    }

    status.textContent = 'Preparing voice reply…';

    speechTimer = setTimeout(speakNext, 40);
  }

  async function connect() {
    try {
      const response = await fetch(endpoint + '?action=init', {
        method: 'GET',
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
        cache: 'no-store'
      });

      const data = await response.json();

      if (!response.ok || !data.ok || !data.csrf) {
        throw new Error(
          data.error ||
          'Could not connect to Tavulani. Refresh and try again.'
        );
      }

      csrf = data.csrf;
      role = String(data.role || 'guest');

      const copy = roleCopy[role] || roleCopy.guest;

      $('tavulani-basic-title').textContent = copy.title;
      $('tavulani-basic-subtitle').textContent = copy.subtitle;
      $('tavulani-basic-intro').textContent = copy.intro;

      input.placeholder = copy.placeholder;

      status.textContent = 'Connected. Read-only mode is active.';

      if (!synth) {
        voiceOn = false;
        voiceButton.textContent = 'Voice unavailable';
        voiceButton.disabled = true;
      }

      if (
        !('SpeechRecognition' in window) &&
        !('webkitSpeechRecognition' in window)
      ) {
        mic.disabled = true;
        mic.title =
          'Voice input is not supported by this browser. You can type instead.';
      }
    } catch (error) {
      status.textContent =
        error && error.message
          ? error.message
          : 'Connection failed. Refresh and try again.';
    }
  }

  launch.addEventListener('click', () => {
    const open = !panel.classList.contains('is-open');

    panel.classList.toggle('is-open', open);
    launch.setAttribute('aria-expanded', String(open));

    if (open) {
      input.focus();
    }
  });

  $('tavulani-basic-close').addEventListener('click', () => {
    panel.classList.remove('is-open');
    launch.setAttribute('aria-expanded', 'false');

    if (recognition) {
      try {
        recognition.abort();
      } catch (_) {}

      recognition = null;
      mic.textContent = '🎙';
    }

    cancelSpeech();
  });

  voiceButton.addEventListener('click', event => {
    voiceOn = !voiceOn;

    event.currentTarget.textContent =
      voiceOn ? '🔊 Voice on' : '🔇 Voice off';

    event.currentTarget.setAttribute(
      'aria-pressed',
      String(voiceOn)
    );

    if (!voiceOn) {
      cancelSpeech();
    }
  });

  $('tavulani-basic-form').addEventListener('submit', async event => {
    event.preventDefault();

    const message = input.value.trim();

    if (!message || busy) return;

    if (!csrf) {
      status.textContent =
        'Not connected. Refresh the page and try again.';
      return;
    }

    busy = true;
    send.disabled = true;

    if (recognition) {
      try {
        recognition.abort();
      } catch (_) {}

      recognition = null;
      mic.textContent = '🎙';
    }

    cancelSpeech();

    addMessage(message, 'user');
    input.value = '';

    status.textContent =
      'Checking your account statistics or accommodation listings…';

    try {
      const response = await fetch(endpoint, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json'
        },
        body: JSON.stringify({ csrf, message })
      });

      const data = await response.json();

      if (!response.ok || !data.ok) {
        throw new Error(data.error || 'Could not get an answer.');
      }

      const answer = String(data.answer || 'No answer was returned.');

      addMessage(answer);
      speak(answer);

      status.textContent = voiceOn
        ? 'Answer ready.'
        : 'Answer ready. Voice is turned off.';
    } catch (error) {
      addMessage(
        error && error.message
          ? error.message
          : 'Please try again.'
      );

      status.textContent =
        'Could not get a response. Please try again.';
    } finally {
      busy = false;
      send.disabled = false;
      log.scrollTop = log.scrollHeight;
      input.focus();
    }
  });

  mic.addEventListener('click', () => {
    const SpeechRecognition =
      window.SpeechRecognition ||
      window.webkitSpeechRecognition;

    if (!SpeechRecognition) {
      status.textContent =
        'Voice input is not supported here. Please type instead.';
      return;
    }

    if (recognition) {
      try {
        recognition.stop();
      } catch (_) {}

      return;
    }

    cancelSpeech();
    finalTranscript = '';

    try {
      recognition = new SpeechRecognition();

      recognition.lang = 'en-ZA';
      recognition.interimResults = true;
      recognition.continuous = false;

      mic.textContent = '■';
      status.textContent = 'Listening… speak now.';

      recognition.onresult = event => {
        let interim = '';

        for (let i = event.resultIndex; i < event.results.length; i++) {
          const spokenText = event.results[i][0].transcript;

          if (event.results[i].isFinal) {
            finalTranscript += spokenText + ' ';
          } else {
            interim += spokenText;
          }
        }

        input.value = (finalTranscript + interim).trim();
      };

      recognition.onerror = event => {
        status.textContent =
          'Microphone issue (' + event.error + '). You can type instead.';
      };

      recognition.onend = () => {
        recognition = null;
        mic.textContent = '🎙';

        input.value =
          finalTranscript.trim() || input.value.trim();

        if (finalTranscript.trim() && !busy) {
          status.textContent = 'I heard you. Sending your question…';

          $('tavulani-basic-form').requestSubmit();
        } else if (input.value.trim()) {
          status.textContent = 'Speech captured. Press Send when ready.';
        } else {
          status.textContent =
            'Ready. Try speaking again or type your question.';
        }
      };

      recognition.start();
    } catch (_) {
      recognition = null;
      mic.textContent = '🎙';

      status.textContent =
        'Microphone unavailable. Allow microphone access or type instead.';
    }
  });

  connect();
})();