(function () {
  "use strict";

  var config = window.ChatbotConfig || {};
  var apiUrl = config.apiUrl || "";
  var apiKey = config.apiKey || "";
  var title = config.title || "College Chatbot";
  var welcome = config.welcomeMessage || "Hello! Ask me about programs, departments, courses, or admissions.";
  var position = config.position === "left" ? "left" : "right";
  var language = config.language || "auto";

  if (!apiUrl) {
    console.warn("Chatbot: apiUrl is required.");
    return;
  }

  var container = document.createElement("div");
  container.className = "chatbot-widget chatbot-" + position;

  var button = document.createElement("button");
  button.className = "chatbot-toggle";
  button.type = "button";
  button.textContent = "Chat";

  var panel = document.createElement("div");
  panel.className = "chatbot-panel";
  panel.setAttribute("aria-hidden", "true");

  var header = document.createElement("div");
  header.className = "chatbot-header";
  header.textContent = title;

  var body = document.createElement("div");
  body.className = "chatbot-body";

  var inputWrap = document.createElement("div");
  inputWrap.className = "chatbot-input";

  var input = document.createElement("input");
  input.type = "text";
  input.placeholder = "Type your question...";
  input.setAttribute("aria-label", "Chatbot input");

  var send = document.createElement("button");
  send.type = "button";
  send.textContent = "Send";

  inputWrap.appendChild(input);
  inputWrap.appendChild(send);

  panel.appendChild(header);
  panel.appendChild(body);
  panel.appendChild(inputWrap);

  container.appendChild(button);
  container.appendChild(panel);
  document.body.appendChild(container);

  function appendMessage(text, role) {
    var msg = document.createElement("div");
    msg.className = "chatbot-message chatbot-" + role;
    msg.textContent = text;
    body.appendChild(msg);
    body.scrollTop = body.scrollHeight;
  }

  function setPanelOpen(open) {
    panel.setAttribute("aria-hidden", open ? "false" : "true");
    panel.style.display = open ? "flex" : "none";
  }

  function resolveLanguage(message) {
    if (language === "auto") {
      return /[\u0600-\u06FF]/.test(message) ? "ar" : "en";
    }
    return language;
  }

  function sendMessage() {
    var message = input.value.trim();
    if (!message) {
      return;
    }

    appendMessage(message, "user");
    input.value = "";

    var typing = document.createElement("div");
    typing.className = "chatbot-message chatbot-bot chatbot-typing";
    typing.textContent = "...";
    body.appendChild(typing);

    fetch(apiUrl.replace(/\/$/, "") + "/api/chat", {
      method: "POST",
      headers: {
        "Content-Type": "application/json",
        "X-Chatbot-Api-Key": apiKey
      },
      body: JSON.stringify({ message: message, language: resolveLanguage(message) })
    })
      .then(function (res) {
        return res.json();
      })
      .then(function (data) {
        body.removeChild(typing);
        appendMessage(data.answer || "Sorry, something went wrong.", "bot");
      })
      .catch(function () {
        body.removeChild(typing);
        appendMessage("Sorry, something went wrong.", "bot");
      });
  }

  button.addEventListener("click", function () {
    var isOpen = panel.getAttribute("aria-hidden") === "false";
    setPanelOpen(!isOpen);
    if (!isOpen && body.childNodes.length === 0) {
      appendMessage(welcome, "bot");
    }
  });

  send.addEventListener("click", sendMessage);
  input.addEventListener("keydown", function (event) {
    if (event.key === "Enter") {
      sendMessage();
    }
  });

  setPanelOpen(false);
})();
