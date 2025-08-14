;(() => {
  if (!window.WS_URL || !window.CURRENT_USER_ID) return

  let ws = null
  let reconnectTimer = null
  let reconnectAttempts = 0
  const maxReconnectAttempts = 5
  const optimisticMessages = window.__optimisticMessages || new Map()
  window.__optimisticMessages = optimisticMessages

  function connectWS() {
    if (ws && (ws.readyState === WebSocket.OPEN || ws.readyState === WebSocket.CONNECTING)) {
      try {
        ws.close()
      } catch (e) {}
    }
    
    try {
      ws = new WebSocket(window.WS_URL)
      
      ws.onopen = () => {
        console.log("WebSocket connected successfully")
        reconnectAttempts = 0
        ws.send(JSON.stringify({ type: "auth", user_id: window.CURRENT_USER_ID }))
      }

      ws.onmessage = (event) => {
        try {
          const msg = JSON.parse(event.data)
          const type = msg.event
          const data = msg.data || {}

          console.log("WebSocket message received:", type, data)

          switch (type) {
            case "new_message":
              return handleNewMessageWS(data)
            case "message_edited":
              return handleMessageEditedWS(data)
            case "message_deleted":
              return handleMessageDeletedWS(data)
            case "message_read_status_update":
              return handleReadStatusUpdateWS(data)
            case "group_update":
              return handleGroupUpdateWS(data)
            case "user_typing":
              return handleTypingWS(data)
            case "user_status_change":
              return handleUserStatusChangeWS(data)
            default:
              console.log("Unknown WebSocket event:", type)
              return
          }
        } catch (e) {
          console.error("WS parse error:", e)
        }
      }

      ws.onclose = (event) => {
        console.log("WebSocket disconnected:", event.code, event.reason)
        if (reconnectAttempts < maxReconnectAttempts) {
          reconnectAttempts++
          const delay = Math.min(1000 * Math.pow(2, reconnectAttempts), 10000)
          console.log(`Reconnecting in ${delay}ms (attempt ${reconnectAttempts}/${maxReconnectAttempts})`)
          reconnectTimer = setTimeout(connectWS, delay)
        } else {
          console.error("Max reconnection attempts reached")
        }
      }
      
      ws.onerror = (e) => {
        console.error("WebSocket error:", e)
        try {
          ws.close()
        } catch (_) {}
      }
    } catch (error) {
      console.error("Error creating WebSocket:", error)
      if (reconnectAttempts < maxReconnectAttempts) {
        reconnectAttempts++
        const delay = Math.min(1000 * Math.pow(2, reconnectAttempts), 10000)
        reconnectTimer = setTimeout(connectWS, delay)
      }
    }
  }

  function handleNewMessageWS(msg) {
    const currentUserId = window.CURRENT_USER_ID
    const activeChatId = window.ACTIVE_CHAT_ID || ""

    let messageIsForCurrentChat = false
    if (msg.group_id && "g_" + msg.group_id === activeChatId) {
      messageIsForCurrentChat = true
    } else if (!msg.group_id && activeChatId && activeChatId.startsWith("u_")) {
      const otherId = Number.parseInt(activeChatId.substring(2))
      if (
        (msg.sender_id == currentUserId && msg.receiver_id == otherId) ||
        (msg.sender_id == otherId && msg.receiver_id == currentUserId)
      ) {
        messageIsForCurrentChat = true
      }
    }
    
    // Update chat list preview for all messages
    if (typeof window.updateChatListPreview === "function") {
      window.updateChatListPreview(msg)
    }

    if (messageIsForCurrentChat) {
      // Remove any optimistic messages from sender
      if (msg.sender_id == currentUserId) {
        for (const [tempId, optMsg] of optimisticMessages.entries()) {
          const optimisticDiv = document.getElementById(`message-${tempId}`)
          if (optimisticDiv) {
            optimisticDiv.remove()
          }
          optimisticMessages.delete(tempId)
        }
      }
      
      // Add the real message
      if (typeof window.appendMessage === "function") {
        window.appendMessage(msg)
      }
    } else {
      // Update unread count for other chats
      if (typeof window.updateUnreadCount === "function") {
        const chatId = msg.group_id ? `g_${msg.group_id}` : `u_${msg.sender_id === currentUserId ? msg.receiver_id : msg.sender_id}`
        window.updateUnreadCount(chatId, 1)
      }
    }
  }

  function handleMessageEditedWS(msg) {
    const el = document.getElementById(`message-${msg.message_id}`)
    if (!el) return
    
    const bubble = el.querySelector(".message-bubble")
    const contentDiv = el.querySelector(".message-content")
    const metaDiv = el.querySelector(".message-meta")
    
    if (contentDiv) {
      const esc = typeof window.escapeHTML === "function" ? window.escapeHTML : (v) => v
      const n2b = typeof window.nl2br === "function" ? window.nl2br : (v) => v
      contentDiv.innerHTML = n2b(esc(msg.message_content || ""))
    }
    
    if (bubble) bubble.dataset.content = msg.message_content || ""
    
    const existingReply = bubble && bubble.querySelector(".reply-preview")
    if (existingReply) existingReply.remove()
    
    if (metaDiv && !metaDiv.querySelector(".edited-label")) {
      const editedLabel = document.createElement("span")
      editedLabel.className = "edited-label"
      editedLabel.textContent = "(ویرایش شده)"
      metaDiv.prepend(editedLabel)
    }
  }

  function handleMessageDeletedWS(msg) {
    const el = document.getElementById(`message-${msg.message_id}`)
    if (!el) return
    
    const bubble = el.querySelector(".message-bubble")
    if (!bubble) return
    
    bubble.classList.add("deleted")
    bubble.innerHTML = `<div class="message-content"><span class="deleted-message-text"><i class="fas fa-ban"></i> پیام حذف شد</span></div>`
    bubble.dataset.content = ""
  }

  function handleReadStatusUpdateWS(data) {
    const el = document.getElementById(`message-${data.message_id}`)
    if (el && data.sender_id == window.CURRENT_USER_ID) {
      const icon = el.querySelector(".read-status i")
      if (icon) {
        if (data.status === "read") icon.className = "fas fa-check-double read"
        else if (data.status === "delivered") icon.className = "fas fa-check-double"
        else icon.className = "fas fa-check"
      }
    }
  }

  function handleGroupUpdateWS(data) {
    const activeChatId = window.ACTIVE_CHAT_ID || ""
    const chatStatus = document.getElementById("chat-status")

    if (activeChatId === `g_${data.group_id}`) {
      // Update header avatar if provided
      if (data.avatar_url) {
        const headAvatar = document.getElementById("chat-header-avatar")
        if (headAvatar) {
          headAvatar.src = data.avatar_url + "?t=" + new Date().getTime()
        }
      }
      
      // Update member count if provided
      if (typeof data.member_count !== "undefined" && chatStatus) {
        chatStatus.textContent = `${data.member_count} عضو`
        chatStatus.dataset.originalStatus = `${data.member_count} عضو`
      }
      
      // Refresh group management if function exists
      if (typeof window.loadGroupMembersForManagement === "function") {
        window.loadGroupMembersForManagement()
      }
    }

    // Update chat item in sidebar
    const chatItem = document.querySelector(`.chat-item[data-chat-id="g_${data.group_id}"]`)
    if (chatItem) {
      if (data.avatar_url) {
        const chatItemAvatar = chatItem.querySelector(".chat-avatar img")
        if (chatItemAvatar) {
          chatItemAvatar.src = data.avatar_url + "?t=" + new Date().getTime()
        }
      }
      
      if (data.deleted) {
        chatItem.remove()
        // If this was the active chat, redirect to main page
        if (activeChatId === `g_${data.group_id}`) {
          window.location.href = 'messages.php'
        }
      }
    }
  }

  function handleUserStatusChangeWS(data) {
    const activeChatId = window.ACTIVE_CHAT_ID || ""
    
    // Update online status in chat header for direct messages
    if (activeChatId.startsWith("u_") && data.user_id == activeChatId.substring(2)) {
      const chatStatus = document.getElementById("chat-status")
      if (chatStatus) {
        if (data.is_online) {
          chatStatus.textContent = "آنلاین"
          chatStatus.dataset.originalStatus = "آنلاین"
        } else {
          // Calculate last seen time
          const lastSeen = new Date(data.last_seen)
          const now = new Date()
          const diff = now - lastSeen
          const minutes = Math.floor(diff / 60000)
          const hours = Math.floor(minutes / 60)
          const days = Math.floor(hours / 24)
          
          let statusText = "آفلاین"
          if (days > 0) statusText = `آخرین بازدید ${days} روز پیش`
          else if (hours > 0) statusText = `آخرین بازدید ${hours} ساعت پیش`
          else if (minutes > 0) statusText = `آخرین بازدید ${minutes} دقیقه پیش`
          else statusText = "آخرین بازدید لحظاتی پیش"
          
          chatStatus.textContent = statusText
          chatStatus.dataset.originalStatus = statusText
        }
      }
    }
    
    // Update chat item status in sidebar
    const chatItem = document.querySelector(`.chat-item[data-chat-id="u_${data.user_id}"]`)
    if (chatItem) {
      const statusIndicator = chatItem.querySelector(".chat-status-indicator")
      if (statusIndicator) {
        statusIndicator.className = `chat-status-indicator ${data.is_online ? 'online' : 'offline'}`
      }
    }
  }

  let typingIndicatorTimer
  const typingTimeout = 3000
  
  function handleTypingWS(data) {
    const activeChatId = window.ACTIVE_CHAT_ID || ""
    const chatStatus = document.getElementById("chat-status")
    
    if (data.chat_id === activeChatId && data.user_id !== window.CURRENT_USER_ID && chatStatus) {
      if (data.clear) {
        // Restore original status
        chatStatus.textContent = chatStatus.dataset.originalStatus || chatStatus.textContent
        chatStatus.classList.remove("typing")
        clearTimeout(typingIndicatorTimer)
      } else {
        // Store original status if not already stored
        if (!chatStatus.dataset.originalStatus) {
          chatStatus.dataset.originalStatus = chatStatus.textContent
        }
        
        chatStatus.textContent = `${data.user_name} در حال تایپ است...`
        chatStatus.classList.add("typing")
        
        clearTimeout(typingIndicatorTimer)
        typingIndicatorTimer = setTimeout(() => {
          chatStatus.textContent = chatStatus.dataset.originalStatus
          chatStatus.classList.remove("typing")
        }, typingTimeout)
      }
    }
  }

  // Expose functions globally for other scripts
  window.WebSocketClient = {
    connect: connectWS,
    send: (data) => {
      if (ws && ws.readyState === WebSocket.OPEN) {
        ws.send(JSON.stringify(data))
      }
    },
    isConnected: () => ws && ws.readyState === WebSocket.OPEN
  }

  // Start connection
  connectWS()
})()
