document.addEventListener("DOMContentLoaded", () => {
    // --- Global Constants (from PHP) ---
    if (typeof ACTIVE_CHAT_ID === "undefined") return;

    // --- Element Selectors ---
    const messageList = document.getElementById("message-list");
    const messageForm = document.getElementById("message-form");
    const messageInput = document.getElementById("message-input");
    const sidebarSearchInput = document.getElementById("sidebar-search-input");
    const chatListContainer = document.getElementById("chat-list-container");
    const searchInChatBtn = document.getElementById("search-in-chat-btn");
    const chatInfoBtn = document.getElementById("chat-info-btn");
    const createGroupBtn = document.getElementById("create-group-btn");

    // Modals & Context Menu
    const contextMenu = document.getElementById("context-menu");
    const editModal = document.getElementById("edit-modal");
    const createGroupModal = document.getElementById("create-group-modal");
    const chatInfoModal = document.getElementById("chat-info-modal");

    // Reply functionality
    const replyPreviewBanner = document.getElementById("reply-preview-banner");
    const replyBannerText = document.getElementById("reply-banner-text");
    const closeReplyBanner = document.getElementById("close-reply-banner");

    let typingTimer;
    let currentReplyId = null;
    let currentContextMenuMsgId = null;
    let currentEditingMsgId = null;
    const originalChatListHTML = chatListContainer.innerHTML;

    // --- WebSocket Connection ---
    // WebSocket is now handled by ws-client.js
    
    // --- Event Handlers ---
    function handleWebSocketEvent(eventName, data) {
        switch (eventName) {
            case "new_message":
                if (data.chat_id === ACTIVE_CHAT_ID) {
                    appendMessage(data);
                }
                // Update chat list preview (implementation needed)
                break;
            case "message_edited":
                if (data.chat_id === ACTIVE_CHAT_ID) updateEditedMessage(data);
                break;
            case "message_deleted":
                if (data.chat_id === ACTIVE_CHAT_ID) updateDeletedMessage(data);
                break;
            // ... other cases
        }
    }

    // --- Message Update Functions ---
    function updateEditedMessage(data) {
        const messageElement = document.getElementById(`message-${data.message_id}`);
        if (!messageElement) return;
        
        const bubble = messageElement.querySelector('.message-bubble');
        const content = messageElement.querySelector('.message-content');
        const meta = messageElement.querySelector('.message-meta');
        
        if (bubble) bubble.dataset.content = data.message_content || '';
        if (content) content.innerHTML = nl2br(escapeHTML(data.message_content || ''));
        if (meta && !meta.querySelector('.edited-label')) {
            const editedLabel = document.createElement('span');
            editedLabel.className = 'edited-label';
            editedLabel.textContent = 'ویرایش شده';
            meta.prepend(editedLabel);
        }
    }
    
    function updateDeletedMessage(data) {
        const messageElement = document.getElementById(`message-${data.message_id}`);
        if (!messageElement) return;
        
        const bubble = messageElement.querySelector('.message-bubble');
        if (!bubble) return;
        
        bubble.classList.add('deleted');
        bubble.innerHTML = `<div class="message-content"><span class="deleted-message-text"><i class="fas fa-ban"></i> پیام حذف شد</span></div>`;
        bubble.dataset.content = '';
    }

    // --- Message Functions ---
    if (messageForm) {
        messageForm.addEventListener("submit", sendMessage);
        messageInput.addEventListener("input", handleTyping);
        messageInput.addEventListener("keydown", (e) => {
            if (e.key === "Enter" && !e.shiftKey) {
                e.preventDefault();
                sendMessage(e);
            }
        });
        
        // File upload handling
        const fileInput = document.getElementById("file-input");
        const attachFileBtn = document.getElementById("attach-file-btn");
        
        if (attachFileBtn && fileInput) {
            attachFileBtn.addEventListener("click", () => fileInput.click());
            fileInput.addEventListener("change", handleFileUpload);
        }
        
        // Emoji picker
        const emojiBtn = document.getElementById("emoji-btn");
        if (emojiBtn) {
            emojiBtn.addEventListener("click", toggleEmojiPicker);
        }
        
        // Voice recording
        const recordBtn = document.getElementById("record-btn");
        if (recordBtn) {
            recordBtn.addEventListener("click", toggleVoiceRecording);
        }
    }
    
    // Context menu for messages
    if (messageList) {
        messageList.addEventListener("contextmenu", showContextMenu);
        messageList.addEventListener("click", hideContextMenu);
    }

    async function sendMessage(e) {
        e.preventDefault();
        const content = messageInput.value.trim();
        if (!content) return;

        // Create optimistic message for immediate display
        const tempId = 'temp_' + Date.now();
        const optimisticMessage = {
            message_id: tempId,
            sender_id: CURRENT_USER_ID,
            message_content: content,
            message_type: 'text',
            timestamp: new Date().toISOString(),
            sender_full_name: 'شما',
            sender_avatar: 'assets/images/default-profile.png',
            reply_to_message_id: currentReplyId || null,
            reply_content: currentReplyId ? getReplyContent(currentReplyId) : null,
            reply_sender_name: currentReplyId ? 'کاربر' : null
        };

        // Add optimistic message to DOM immediately
        appendMessage(optimisticMessage);
        
        // Clear input and reply
        messageInput.value = "";
        messageInput.style.height = "auto";
        clearReply();

        const formData = new FormData();
        formData.append("action", "send_message");
        formData.append("chat_id", ACTIVE_CHAT_ID);
        formData.append("message", content);
        if (currentReplyId) {
            formData.append("reply_to", currentReplyId);
        }

        try {
            const response = await fetch("messages.php", { method: "POST", body: formData });
            const result = await response.json();

            if (result.success) {
                // Remove optimistic message and let WebSocket handle the real message
                const tempElement = document.getElementById(`message-${tempId}`);
                if (tempElement) {
                    tempElement.remove();
                }
            } else {
                // Remove optimistic message on error
                const tempElement = document.getElementById(`message-${tempId}`);
                if (tempElement) {
                    tempElement.remove();
                }
                alert("خطا: " + (result.error || 'خطای ناشناخته'));
            }
        } catch (error) {
            // Remove optimistic message on error
            const tempElement = document.getElementById(`message-${tempId}`);
            if (tempElement) {
                tempElement.remove();
            }
            console.error("Send message error:", error);
            alert("خطا در برقراری ارتباط با سرور");
        }
    }
    
    function getReplyContent(messageId) {
        const messageElement = document.getElementById(`message-${messageId}`);
        if (messageElement) {
            const bubble = messageElement.querySelector('.message-bubble');
            return bubble ? bubble.dataset.content : '';
        }
        return '';
    }

    function appendMessage(msg) {
        if (document.getElementById(`message-${msg.message_id}`)) return;
        const template = createMessageTemplate(msg);
        messageList.insertAdjacentHTML("beforeend", template);
        scrollToBottom();
    }
    
    function createMessageTemplate(msg) {
        const isOwn = msg.sender_id == CURRENT_USER_ID;
        const isGroup = msg.group_id != null;
        const time = new Date(msg.timestamp).toLocaleTimeString("fa-IR", { hour: "2-digit", minute: "2-digit" });

        // Main container classes
        let containerClasses = ['message-container'];
        if (isOwn) containerClasses.push('own');
        if (isGroup) containerClasses.push('group-message');

        // Sender avatar for group messages
        const senderAvatarHTML = !isOwn && isGroup
            ? `<img src="${escapeHTML(msg.sender_avatar)}" class="message-sender-avatar" alt="sender">`
            : '';

        // Sender name for group messages
        const senderNameHTML = !isOwn && isGroup
            ? `<div class="sender-name">${escapeHTML(msg.sender_full_name)}</div>`
            : '';
        
        // Reply Preview
        const replyHTML = msg.reply_to_message_id
            ? `<div class="reply-preview">
                 <div class="reply-sender">${escapeHTML(msg.reply_sender_name || 'کاربر')}</div>
                 <div class="reply-content">${escapeHTML(msg.reply_content || '...')}</div>
               </div>`
            : '';

        // Message Content (Text, Image, Audio, File)
        let messageContentHTML = '';
        if (msg.message_type === 'image' && msg.file_path) {
            messageContentHTML = `<img src="${escapeHTML(msg.file_path)}" alt="تصویر" class="message-image" loading="lazy">`;
        } else if (msg.message_type === 'audio' && msg.file_path) {
            messageContentHTML = `<audio controls src="${escapeHTML(msg.file_path)}"></audio>`;
        } else if (msg.message_type === 'file' && msg.file_path) {
            messageContentHTML = `<a href="${escapeHTML(msg.file_path)}" target="_blank" class="message-file">
                                    <i class="fa fa-file"></i>
                                    <span>${escapeHTML(msg.file_path.split('/').pop())}</span>
                                  </a>`;
        }
        if (msg.message_content) {
            messageContentHTML += nl2br(escapeHTML(msg.message_content));
        }

        // Message Meta
        const metaHTML = `
            <div class="message-meta">
                ${msg.is_edited ? '<span class="edited-label">ویرایش شده</span>' : ''}
                <span class="message-time">${time}</span>
                ${isOwn ? '<span class="read-status"><i class="fa fa-check"></i></span>' : ''}
            </div>`;

        return `
            <div class="${containerClasses.join(' ')}" id="message-${msg.message_id}" data-message-id="${msg.message_id}">
                ${senderAvatarHTML}
                <div class="message-bubble" data-content="${escapeHTML(msg.message_content || '')}">
                    ${senderNameHTML}
                    ${replyHTML}
                    <div class="message-content">${messageContentHTML}</div>
                    ${metaHTML}
                </div>
            </div>
        `;
    }

    // --- Search Functionality ---
    sidebarSearchInput.addEventListener("input", handleSidebarSearch);

    async function handleSidebarSearch(e) {
        const searchTerm = e.target.value.trim().toLowerCase();
        if (searchTerm.length === 0) {
            chatListContainer.innerHTML = originalChatListHTML;
            return;
        }

        try {
            const formData = new FormData();
            formData.append("action", "search_chats");
            formData.append("search_term", searchTerm);

            const response = await fetch("messages.php", { method: "POST", body: formData });
            const result = await response.json();

            if (result.success) {
                renderSearchResults(result.results);
            }
        } catch (error) {
            console.error("Search error:", error);
        }
    }

    function renderSearchResults(results) {
        if (results.length === 0) {
            chatListContainer.innerHTML = `<p class="no-chats">نتیجه‌ای یافت نشد.</p>`;
            return;
        }
        chatListContainer.innerHTML = results.map(chat => `
            <a href="?chat_id=${chat.id}" class="chat-item" data-chat-id="${chat.id}">
                <img src="${escapeHTML(chat.avatar)}" alt="avatar" class="chat-avatar">
                <div class="chat-info">
                    <div class="chat-name">${escapeHTML(chat.name)}</div>
                    <div class="chat-preview">نتیجه جستجو</div>
                </div>
            </a>
        `).join('');
    }

    if (searchInChatBtn) {
        searchInChatBtn.addEventListener("click", async () => {
            const searchTerm = prompt("جستجو در این چت:");
            if (!searchTerm || searchTerm.trim() === '') return;

            const formData = new FormData();
            formData.append("action", "search_messages_in_chat");
            formData.append("chat_id", ACTIVE_CHAT_ID);
            formData.append("search_term", searchTerm);

            try {
                const response = await fetch("messages.php", { method: "POST", body: formData });
                const result = await response.json();
                if (result.success && result.results.length > 0) {
                    messageList.innerHTML = '';
                    result.results.forEach(msg => {
                        let highlightedContent = escapeHTML(msg.message_content).replace(
                            new RegExp(escapeHTML(searchTerm), "gi"),
                            (match) => `<mark>${match}</mark>`
                        );
                        msg.message_content = highlightedContent; // Temporarily replace for template
                        const msgElementHTML = createMessageTemplate(msg);
                        // A bit of a hack to inject HTML content
                        messageList.innerHTML += msgElementHTML.replace(highlightedContent, msg.message_content);
                    });
                    scrollToBottom();
                } else {
                    alert("پیامی یافت نشد.");
                }
            } catch (error) {
                console.error("Search in chat error:", error);
            }
        });
    }

    // --- Chat Info Modal ---
    if (chatInfoBtn) {
        chatInfoBtn.addEventListener("click", showChatInfo);
    }

    async function showChatInfo() {
        const formData = new FormData();
        formData.append("action", "get_chat_info");
        formData.append("chat_id", ACTIVE_CHAT_ID);

        try {
            const response = await fetch("messages.php", { method: "POST", body: formData });
            const result = await response.json();
            if (result.success) {
                populateChatInfoModal(result.chat_info);
                chatInfoModal.style.display = 'flex';
            } else {
                alert(result.error || 'خطا در دریافت اطلاعات چت');
            }
        } catch (error) {
            console.error("Get chat info error:", error);
        }
    }

    function populateChatInfoModal(info) {
        const modalContent = chatInfoModal.querySelector('.modal-content');
        let membersHTML = '';
        if (info.type === 'group') {
            membersHTML = `
                <h4>اعضای گروه (${info.member_count})</h4>
                <ul class="group-members-list">
                    ${info.members.map(member => `
                        <li>
                            <img src="${escapeHTML(member.profile_image)}" alt="avatar">
                            <span>${escapeHTML(member.full_name)}</span>
                            ${info.is_creator && member.id != CURRENT_USER_ID ? `<button class="remove-member-btn" data-user-id="${member.id}">&times;</button>` : ''}
                        </li>
                    `).join('')}
                </ul>
            `;
            // Add group management options if creator
            if (info.is_creator) {
                membersHTML += `
                    <div class="group-management">
                        <h5>مدیریت گروه</h5>
                        <button id="add-member-btn" class="btn-primary">افزودن عضو</button>
                        <label for="group-avatar-input" class="btn-secondary" style="cursor:pointer; display:inline-block; padding:8px 16px; margin:5px;">تغییر عکس گروه</label>
                        <input type="file" id="group-avatar-input" accept="image/*" style="display:none;">
                        <button id="delete-group-btn" class="btn-secondary" style="color: var(--danger-color); background-color: #ffebee;">حذف گروه</button>
                    </div>
                `;
            }
        }

        modalContent.innerHTML = `
            <span class="close-button" data-close-modal="chat-info-modal">&times;</span>
            <div class="chat-info-header">
                <img id="chat-info-avatar" src="${escapeHTML(info.avatar)}" alt="avatar">
                <h3>${escapeHTML(info.name)}</h3>
                <p>${info.type === 'user' ? info.online_status : `سازنده: ${escapeHTML(info.creator_name)}`}</p>
            </div>
            ${membersHTML}
        `;

        // Bind group management events
        if (info.type === 'group' && info.is_creator) {
            const addMemberBtn = modalContent.querySelector('#add-member-btn');
            const avatarInput = modalContent.querySelector('#group-avatar-input');
            const deleteGroupBtn = modalContent.querySelector('#delete-group-btn');

            if (addMemberBtn) {
                addMemberBtn.addEventListener('click', async () => {
                    // load only users not in group
                    try {
                        const fd = new FormData();
                        fd.append('action', 'get_users_not_in_group');
                        fd.append('chat_id', ACTIVE_CHAT_ID);
                        const res = await fetch('messages.php', { method: 'POST', body: fd });
                        const json = await res.json();
                        if (json.success) {
                            // populate add-member modal list
                            const addList = document.getElementById('add-member-users-list');
                            const modal = document.getElementById('add-member-modal');
                            if (addList && modal) {
                                addList.innerHTML = json.users.map(u => `
                                    <div class="user-selection-item">
                                        <input type="checkbox" value="${u.id}" class="user-checkbox" id="add-u-${u.id}">
                                        <label for="add-u-${u.id}">
                                            <img class="user-avatar" src="${escapeHTML(u.profile_image || 'assets/images/default-profile.png')}">
                                            <span>${escapeHTML(u.full_name)}</span>
                                        </label>
                                    </div>
                                `).join('');
                                modal.style.display = 'flex';
                            }
                        }
                    } catch (e) { console.error(e); }
                });
            }

            if (avatarInput) {
                avatarInput.addEventListener('change', async (e) => {
                    const file = e.target.files[0];
                    if (!file) return;
                    
                    // upload image first
                    const up = new FormData();
                    up.append('file', file);
                    try {
                        const upRes = await fetch('upload.php', { method: 'POST', body: up });
                        const upJson = await upRes.json();
                        if (upJson.success) {
                            const fd = new FormData();
                            fd.append('action', 'update_group_avatar');
                            fd.append('chat_id', ACTIVE_CHAT_ID);
                            fd.append('image_path', upJson.file_path);
                            const res = await fetch('messages.php', { method: 'POST', body: fd });
                            const json = await res.json();
                            if (json.success) {
                                const img = document.getElementById('chat-info-avatar');
                                if (img) img.src = json.avatar + '?t=' + Date.now();
                                
                                // Also update header avatar
                                const headerAvatar = document.getElementById('chat-header-avatar');
                                if (headerAvatar) headerAvatar.src = json.avatar + '?t=' + Date.now();
                                
                                alert('عکس گروه با موفقیت تغییر یافت');
                            } else {
                                alert(json.error || 'خطا در به‌روزرسانی تصویر گروه');
                            }
                        } else {
                            alert(upJson.error || 'خطا در آپلود تصویر');
                        }
                    } catch (err) { console.error(err); }
                });
            }

            if (deleteGroupBtn) {
                deleteGroupBtn.addEventListener('click', async () => {
                    if (!confirm('آیا از حذف این گروه اطمینان دارید؟ این عمل غیرقابل بازگشت است.')) return;
                    
                    const fd = new FormData();
                    fd.append('action', 'delete_group');
                    fd.append('chat_id', ACTIVE_CHAT_ID);
                    
                    try {
                        const res = await fetch('messages.php', { method: 'POST', body: fd });
                        const json = await res.json();
                        if (json.success) {
                            alert('گروه با موفقیت حذف شد');
                            window.location.href = 'messages.php';
                        } else {
                            alert(json.error || 'خطا در حذف گروه');
                        }
                    } catch (err) {
                        console.error(err);
                        alert('خطا در برقراری ارتباط با سرور');
                    }
                });
            }

            // remove member buttons
            modalContent.querySelectorAll('.remove-member-btn').forEach(btn => {
                btn.addEventListener('click', async () => {
                    const userId = btn.getAttribute('data-user-id');
                    if (!confirm('آیا از حذف این عضو اطمینان دارید؟')) return;
                    
                    const fd = new FormData();
                    fd.append('action', 'remove_group_member');
                    fd.append('chat_id', ACTIVE_CHAT_ID);
                    fd.append('user_id', userId);
                    
                    try {
                        const res = await fetch('messages.php', { method: 'POST', body: fd });
                        const json = await res.json();
                        if (json.success) {
                            alert('عضو با موفقیت حذف شد');
                            showChatInfo(); // Refresh the modal
                        } else {
                            alert(json.error || 'خطا در حذف عضو');
                        }
                    } catch (err) {
                        console.error(err);
                        alert('خطا در برقراری ارتباط با سرور');
                    }
                });
            });
        }
    }
    
    // --- File Upload Functions ---
    async function handleFileUpload(e) {
        const file = e.target.files[0];
        if (!file) return;
        
        const formData = new FormData();
        formData.append("file", file);
        
        try {
            const response = await fetch("upload.php", { method: "POST", body: formData });
            const result = await response.json();
            
            if (result.success) {
                // Send message with file
                const messageFormData = new FormData();
                messageFormData.append("action", "send_message");
                messageFormData.append("chat_id", ACTIVE_CHAT_ID);
                messageFormData.append("file_path", result.file_path);
                messageFormData.append("message", "");
                
                if (currentReplyId) {
                    messageFormData.append("reply_to", currentReplyId);
                }
                
                const msgResponse = await fetch("messages.php", { method: "POST", body: messageFormData });
                const msgResult = await msgResponse.json();
                
                if (msgResult.success) {
                    clearReply();
                } else {
                    alert("خطا در ارسال فایل: " + (msgResult.error || 'خطای ناشناخته'));
                }
            } else {
                alert("خطا در آپلود فایل: " + (result.error || 'خطای ناشناخته'));
            }
        } catch (error) {
            console.error("File upload error:", error);
            alert("خطا در آپلود فایل");
        }
        
        // Reset file input
        e.target.value = "";
    }
    
    // --- Emoji Picker Functions ---
    function toggleEmojiPicker() {
        const emojiPicker = document.getElementById("emoji-picker");
        const emojiBtn = document.getElementById("emoji-btn");
        if (!emojiPicker || !emojiBtn) return;
        
        if (emojiPicker.style.display === "none" || emojiPicker.style.display === "") {
            emojiPicker.style.display = "block";
            populateEmojiPicker();
            
            // Position the emoji picker below the button
            const btnRect = emojiBtn.getBoundingClientRect();
            emojiPicker.style.position = 'absolute';
            emojiPicker.style.top = (btnRect.bottom + 5) + 'px';
            emojiPicker.style.left = (btnRect.left - 200) + 'px'; // Adjust for RTL
            emojiPicker.style.zIndex = '1000';
        } else {
            emojiPicker.style.display = "none";
        }
    }
    
    function populateEmojiPicker() {
        const emojiPicker = document.getElementById("emoji-picker");
        if (!emojiPicker) return;
        
        // لیست کامل‌تر ایموجی‌ها
        const emojiCategories = {
            "صورتک‌ها": ["😀", "😃", "😄", "😁", "😆", "😅", "😂", "🤣", "😊", "😇", "🙂", "🙃", "😉", "😌", "😍", "🥰", "😘", "😗", "😙", "😚", "😋", "😛", "😝", "😜", "🤪", "🤨", "🧐", "🤓", "😎", "🤩", "🥳", "😏", "😒", "😞", "😔", "😟", "😕", "🙁", "☹️", "😣", "😖", "😫", "😩", "🥺", "😢", "😭", "😤", "😠", "😡", "🤬", "🤯", "😳", "🥵", "🥶", "😱", "😨", "😰", "😥", "😓", "🤗", "🤔", "🤭", "🤫", "🤥", "😶", "😐", "😑", "😯", "😦", "😧", "😮", "😲", "🥱", "😴", "🤤", "😪", "😵", "🤐", "🥴", "🤢", "🤮", "🤧", "😷", "🤒", "🤕"],
            "حیوانات": ["🐶", "🐱", "🐭", "🐹", "🐰", "🦊", "🐻", "🐼", "🐨", "🐯", "🦁", "🐮", "🐷", "🐸", "🐵", "🐔", "🐧", "🐦", "🐤", "🦆", "🦅", "🦉", "🦇", "🐺", "🐗", "🐴", "🦄", "🐝", "🐛", "🦋", "🐌", "🐞", "🐜", "🦟", "🦗", "🕷", "🦂", "🐢", "🐍", "🦎", "🦖", "🦕", "🐙", "🦑", "🦐", "🦞", "🦀", "🐡", "🐠", "🐟", "🐬", "🐳", "🐋", "🦈", "🐊", "🐅", "🐆", "🦓", "🦍", "🦧", "🦣", "🐘", "🦛", "🦏", "🐪", "🐫", "🦒", "🦘", "🦬", "🐃", "🐂", "🐄", "🐎", "🐖", "🐏", "🐑", "🦙", "🐐", "🦌", "🐕", "🐩", "🦮", "🐕‍🦺", "🐈", "🐈‍⬛", "🪶", "🐓", "🦃", "🦤", "🦚", "🦜", "🦢", "🦩", "🕊", "🐇", "🦝", "🦨", "🦡", "🦫", "🦦", "🦥", "🐁", "🐀", "🐿", "🦔"],
            "اشیا": ["⌚️", "📱", "📲", "💻", "⌨️", "🖥", "🖨", "🖱", "🖲", "🕹", "🗜", "💽", "💾", "💿", "📀", "📼", "📷", "📸", "📹", "🎥", "📽", "🎞", "📞", "☎️", "📟", "📠", "📺", "📻", "🎙", "🎚", "🎛", "🧭", "⏱", "⏲", "⏰", "🕰", "⌛️", "⏳", "📡", "🔋", "🔌", "💡", "🔦", "🕯", "🪔", "🧯", "🛢", "💸", "💵", "💴", "💶", "💷", "💰", "💳", "💎", "⚖️", "🧰", "🔧", "🔨", "⚒", "🛠", "⛏", "🔩", "⚙️", "🧱", "⛓", "🧲", "🔫", "💣", "🧨", "🪓", "🔪", "🗡", "⚔️", "🛡", "🚬", "⚰️", "🪦", "⚱️", "🏺", "🔮", "📿", "🧿", "💈", "⚗️", "🔭", "🔬", "🕳", "🩹", "🩺", "💊", "💉", "🩸", "🧬", "🦠", "🧫", "🧪", "🌡", "🧹", "🧺", "🧻", "🚽", "🪠", "🚿", "🛁", "🪤", "🪒", "🧷", "🧴", "🧼", "🪥", "🧽", "🧯", "🛒", "🚬", "⚰️", "🪦", "⚱️", "🏺"]
        };

        let emojiHTML = '';
        for (const [category, emojis] of Object.entries(emojiCategories)) {
            emojiHTML += `<div class="emoji-category"><h4>${category}</h4><div class="emoji-grid">`;
            emojiHTML += emojis.map(emoji => `<span class="emoji-item" data-emoji="${emoji}">${emoji}</span>`).join('');
            emojiHTML += `</div></div>`;
        }

        emojiPicker.innerHTML = emojiHTML;
        
        // اضافه کردن event listener برای ایموجی‌ها
        const emojiItems = emojiPicker.querySelectorAll('.emoji-item');
        emojiItems.forEach(item => {
            item.addEventListener('click', () => {
                const emoji = item.dataset.emoji;
                insertEmoji(emoji);
            });
        });
    }
    
    function insertEmoji(emoji) {
        if (messageInput) {
            const start = messageInput.selectionStart;
            const end = messageInput.selectionEnd;
            const text = messageInput.value;
            messageInput.value = text.substring(0, start) + emoji + text.substring(end);
            messageInput.selectionStart = messageInput.selectionEnd = start + emoji.length;
            messageInput.focus();
        }
        
        // Hide emoji picker
        const emojiPicker = document.getElementById("emoji-picker");
        if (emojiPicker) {
            emojiPicker.style.display = "none";
        }
    }
    
    // --- Voice Recording Functions ---
    let mediaRecorder = null;
    let audioChunks = [];
    let isRecording = false;
    
    async function toggleVoiceRecording() {
        if (isRecording) {
            stopRecording();
        } else {
            startRecording();
        }
    }
    
    async function startRecording() {
        try {
            const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
            mediaRecorder = new MediaRecorder(stream);
            audioChunks = [];
            
            mediaRecorder.ondataavailable = (event) => {
                audioChunks.push(event.data);
            };
            
            mediaRecorder.onstop = () => {
                const audioBlob = new Blob(audioChunks, { type: 'audio/wav' });
                const audioUrl = URL.createObjectURL(audioBlob);
                
                // Show voice recorder modal
                const modal = document.getElementById("voice-recorder-modal");
                const player = document.getElementById("voice-player");
                const recorderDisplay = document.getElementById("recorder-display");
                const playerDisplay = document.getElementById("player-display");
                
                if (modal && player && recorderDisplay && playerDisplay) {
                    player.src = audioUrl;
                    recorderDisplay.style.display = "none";
                    playerDisplay.style.display = "block";
                    modal.style.display = "flex";
                }
            };
            
            mediaRecorder.start();
            isRecording = true;
            
            // Update UI
            const recordBtn = document.getElementById("record-btn");
            if (recordBtn) {
                recordBtn.classList.add("recording");
                recordBtn.innerHTML = '<i class="fa fa-stop"></i>';
            }
            
        } catch (error) {
            console.error("Error starting recording:", error);
            alert("خطا در شروع ضبط صدا");
        }
    }
    
    function stopRecording() {
        if (mediaRecorder && isRecording) {
            mediaRecorder.stop();
            isRecording = false;
            
            // Update UI
            const recordBtn = document.getElementById("record-btn");
            if (recordBtn) {
                recordBtn.classList.remove("recording");
                recordBtn.innerHTML = '<i class="fa fa-microphone"></i>';
            }
            
            // Stop all tracks
            if (mediaRecorder.stream) {
                mediaRecorder.stream.getTracks().forEach(track => track.stop());
            }
        }
    }
    
    // --- Context Menu Functions ---
    function showContextMenu(e) {
        e.preventDefault();
        const messageElement = e.target.closest('.message-container');
        if (!messageElement) return;
        
        const messageId = messageElement.dataset.messageId;
        const isOwn = messageElement.classList.contains('own');
        
        if (!isOwn) return; // Only show context menu for own messages
        
        currentContextMenuMsgId = messageId;
        
        const contextMenu = document.getElementById("context-menu");
        if (contextMenu) {
            contextMenu.style.display = "block";
            contextMenu.style.left = e.pageX + "px";
            contextMenu.style.top = e.pageY + "px";
        }
    }
    
    function hideContextMenu() {
        const contextMenu = document.getElementById("context-menu");
        if (contextMenu) {
            contextMenu.style.display = "none";
        }
        currentContextMenuMsgId = null;
    }
    
    // --- Group Management Functions ---
    async function loadUsersForGroup() {
        try {
            const formData = new FormData();
            formData.append("action", "get_users_for_group");
            
            const response = await fetch("messages.php", { method: "POST", body: formData });
            const result = await response.json();
            
            if (result.success) {
                populateGroupMembersList(result.users);
            } else {
                alert("خطا در بارگذاری لیست کاربران: " + (result.error || 'خطای ناشناخته'));
            }
        } catch (error) {
            console.error("Load users error:", error);
            alert("خطا در بارگذاری لیست کاربران");
        }
    }
    
    async function loadAllUsers() {
        try {
            const formData = new FormData();
            formData.append("action", "get_all_users");
            
            const response = await fetch("messages.php", { method: "POST", body: formData });
            const result = await response.json();
            
            if (result.success) {
                populateCreateChatUsersList(result.users);
            } else {
                alert("خطا در بارگذاری لیست کاربران: " + (result.error || 'خطای ناشناخته'));
            }
        } catch (error) {
            console.error("Load users error:", error);
            alert("خطا در بارگذاری لیست کاربران");
        }
    }
    
    function populateCreateChatUsersList(users) {
        const usersList = document.getElementById("create-chat-users-list");
        if (!usersList) return;
        
        usersList.innerHTML = users.map(user => `
            <div class="user-selection-item">
                <input type="radio" name="selected-user" id="chat-user-${user.id}" value="${user.id}" class="user-radio">
                <label for="chat-user-${user.id}">
                    <img src="${escapeHTML(user.profile_image || 'assets/images/default-profile.png')}" alt="avatar" class="user-avatar">
                    <span>${escapeHTML(user.full_name)}</span>
                </label>
            </div>
        `).join('');
    }
    
    function populateGroupMembersList(users) {
        const membersList = document.getElementById("group-members-list");
        if (!membersList) return;
        
        membersList.innerHTML = users.map(user => `
            <div class="user-selection-item">
                <input type="checkbox" id="user-${user.id}" value="${user.id}" class="user-checkbox">
                <label for="user-${user.id}">
                    <img src="${escapeHTML(user.profile_image || 'assets/images/default-profile.png')}" alt="avatar" class="user-avatar">
                    <span>${escapeHTML(user.full_name)}</span>
                </label>
            </div>
        `).join('');
    }
    
    async function handleCreateGroup(e) {
        e.preventDefault();
        
        const groupNameInput = document.getElementById("group-name-input");
        const groupName = groupNameInput.value.trim();
        
        if (!groupName) {
            alert("نام گروه الزامی است");
            return;
        }
        
        const selectedUsers = Array.from(document.querySelectorAll('.user-checkbox:checked')).map(cb => parseInt(cb.value));
        
        if (selectedUsers.length === 0) {
            alert("حداقل یک عضو باید انتخاب شود");
            return;
        }
        
        try {
            const formData = new FormData();
            formData.append("action", "create_group");
            formData.append("group_name", groupName);
            formData.append("members", JSON.stringify(selectedUsers));
            
            const response = await fetch("messages.php", { method: "POST", body: formData });
            const result = await response.json();
            
            if (result.success) {
                alert("گروه با موفقیت ایجاد شد");
                createGroupModal.style.display = 'none';
                groupNameInput.value = '';
                
                // Uncheck all checkboxes
                document.querySelectorAll('.user-checkbox').forEach(cb => cb.checked = false);
                
                // Reload page to show new group
                location.reload();
            } else {
                alert("خطا در ایجاد گروه: " + (result.error || 'خطای ناشناخته'));
            }
        } catch (error) {
            console.error("Create group error:", error);
            alert("خطا در برقراری ارتباط با سرور");
        }
    }
    
    // Additional group management functions
    async function removeGroupMember(userId) {
        if (!confirm("آیا از حذف این عضو اطمینان دارید؟")) return;
        
        const formData = new FormData();
        formData.append("action", "remove_group_member");
        formData.append("group_id", ACTIVE_CHAT_ID.replace('g_', ''));
        formData.append("user_id", userId);
        
        try {
            const response = await fetch("messages.php", { method: "POST", body: formData });
            const result = await response.json();
            
            if (result.success) {
                alert("عضو با موفقیت حذف شد");
                // Refresh chat info
                showChatInfo();
            } else {
                alert("خطا در حذف عضو: " + (result.error || 'خطای ناشناخته'));
            }
        } catch (error) {
            console.error("Remove member error:", error);
            alert("خطا در برقراری ارتباط با سرور");
        }
    }
    
    async function showAddMemberModal() {
        const addMemberModal = document.getElementById("add-member-modal");
        if (addMemberModal) {
            addMemberModal.style.display = 'flex';
            loadUsersForGroup();
        }
    }
    
    async function deleteGroup() {
        if (!confirm("آیا از حذف این گروه اطمینان دارید؟ این عمل غیرقابل بازگشت است.")) return;
        
        const formData = new FormData();
        formData.append("action", "delete_group");
        formData.append("group_id", ACTIVE_CHAT_ID.replace('g_', ''));
        
        try {
            const response = await fetch("messages.php", { method: "POST", body: formData });
            const result = await response.json();
            
            if (result.success) {
                alert("گروه با موفقیت حذف شد");
                window.location.href = 'messages.php';
            } else {
                alert("خطا در حذف گروه: " + (result.error || 'خطای ناشناخته'));
            }
        } catch (error) {
            console.error("Delete group error:", error);
            alert("خطا در برقراری ارتباط با سرور");
        }
    }
    
    // --- Chat Management Functions ---
    async function handleStartChat() {
        const selectedUser = document.querySelector('input[name="selected-user"]:checked');
        if (!selectedUser) {
            alert("لطفاً یک کاربر انتخاب کنید");
            return;
        }
        
        const userId = selectedUser.value;
        const chatId = 'u_' + userId;
        
        // Close modal
        const modal = document.getElementById("create-chat-modal");
        if (modal) {
            modal.style.display = 'none';
        }
        
        // Redirect to chat
        window.location.href = `messages.php?chat_id=${chatId}`;
    }
    
    async function handleAddSelectedMembers() {
        const selectedUsers = Array.from(document.querySelectorAll('#add-member-users-list .user-checkbox:checked')).map(cb => parseInt(cb.value));
        
        if (selectedUsers.length === 0) {
            alert("لطفاً حداقل یک عضو انتخاب کنید");
            return;
        }
        
        try {
            const formData = new FormData();
            formData.append("action", "add_group_members");
            formData.append("chat_id", ACTIVE_CHAT_ID);
            formData.append("members", JSON.stringify(selectedUsers));
            
            const response = await fetch("messages.php", { method: "POST", body: formData });
            const result = await response.json();
            
            if (result.success) {
                alert("اعضا با موفقیت اضافه شدند");
                // Close modal
                const modal = document.getElementById("add-member-modal");
                if (modal) {
                    modal.style.display = 'none';
                }
                // Refresh chat info
                showChatInfo();
            } else {
                alert("خطا در افزودن اعضا: " + (result.error || 'خطای ناشناخته'));
            }
        } catch (error) {
            console.error("Add members error:", error);
            alert("خطا در برقراری ارتباط با سرور");
        }
    }
    
    // --- Message Action Functions ---
    function replyToMessage(messageId) {
        const messageElement = document.getElementById(`message-${messageId}`);
        if (!messageElement) return;
        
        const bubble = messageElement.querySelector('.message-bubble');
        const content = bubble.dataset.content || 'فایل';
        const senderName = messageElement.querySelector('.sender-name')?.textContent || 'شما';
        const messageType = messageElement.querySelector('.message-type')?.dataset.type || 'text';
        
        currentReplyId = messageId;
        replyBannerText.innerHTML = `
            <div class="reply-preview-small">
                <div class="reply-sender">پاسخ به ${escapeHTML(senderName)}</div>
                <div class="reply-content">${messageType === 'text' ? escapeHTML(content) : `[${messageType === 'image' ? 'عکس' : messageType === 'audio' ? 'صوت' : 'فایل'}]`}</div>
            </div>
        `;
        replyPreviewBanner.style.display = "flex";
        
        // اسکرول به قسمت ورودی پیام
        messageInput.focus();
    }
    
    async function editMessage(messageId) {
        const messageElement = document.getElementById(`message-${messageId}`);
        if (!messageElement) return;
        
        const bubble = messageElement.querySelector('.message-bubble');
        const content = bubble.dataset.content || '';
        
        if (editModal) {
            const textarea = document.getElementById("edit-modal-textarea");
            if (textarea) {
                textarea.value = content;
                editModal.style.display = "flex";
                currentEditingMsgId = messageId;
                textarea.focus();
            }
        }
    }
    
    async function deleteMessage(messageId) {
        if (!confirm("آیا از حذف این پیام اطمینان دارید؟")) return;
        
        const formData = new FormData();
        formData.append("action", "delete_message");
        formData.append("message_id", messageId);
        
        try {
            const response = await fetch("messages.php", { method: "POST", body: formData });
            const result = await response.json();
            
            if (result.success) {
                const messageElement = document.getElementById(`message-${messageId}`);
                if (messageElement) {
                    messageElement.remove();
                }
            } else {
                alert("خطا در حذف پیام: " + (result.error || 'خطای ناشناخته'));
            }
        } catch (error) {
            console.error("Delete message error:", error);
            alert("خطا در برقراری ارتباط با سرور");
        }
    }
    
    async function sendVoiceMessage() {
        const player = document.getElementById("voice-player");
        if (!player || !player.src) return;
        
        // Convert blob URL to file and upload
        try {
            const response = await fetch(player.src);
            const blob = await response.blob();
            
            const formData = new FormData();
            formData.append("file", blob, "voice_message.wav");
            
            const uploadResponse = await fetch("upload.php", { method: "POST", body: formData });
            const result = await uploadResponse.json();
            
            if (result.success) {
                // Send message with voice file
                const messageFormData = new FormData();
                messageFormData.append("action", "send_message");
                messageFormData.append("chat_id", ACTIVE_CHAT_ID);
                messageFormData.append("file_path", result.file_path);
                messageFormData.append("message", "");
                
                if (currentReplyId) {
                    messageFormData.append("reply_to", currentReplyId);
                }
                
                const msgResponse = await fetch("messages.php", { method: "POST", body: messageFormData });
                const msgResult = await msgResponse.json();
                
                if (msgResult.success) {
                    clearReply();
                    // Close modal
                    const modal = document.getElementById("voice-recorder-modal");
                    if (modal) {
                        modal.style.display = "none";
                    }
                } else {
                    alert("خطا در ارسال پیام صوتی: " + (msgResult.error || 'خطای ناشناخته'));
                }
            } else {
                alert("خطا در آپلود فایل صوتی: " + (result.error || 'خطای ناشناخته'));
            }
        } catch (error) {
            console.error("Voice message error:", error);
            alert("خطا در ارسال پیام صوتی");
        }
    }
    
    // --- Utility Functions ---
    function scrollToBottom() {
        if (messageList) {
            messageList.scrollTop = messageList.scrollHeight;
        }
    }

    function escapeHTML(str) {
        if (str === null || typeof str === 'undefined') return '';
        return str.toString()
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }

    function nl2br(str) {
        return str.replace(/\r\n|\r|\n/g, "<br>");
    }

    function handleTyping() {
        // Auto-resize textarea
        messageInput.style.height = "auto";
        messageInput.style.height = Math.min(messageInput.scrollHeight, 120) + "px";
        
        // Send typing indicator
        if (window.WebSocketClient && window.WebSocketClient.isConnected()) {
            window.WebSocketClient.send({
                type: 'typing',
                chat_id: ACTIVE_CHAT_ID,
                is_typing: true
            });
        }
        
        // Clear typing indicator after delay
        clearTimeout(typingTimer);
        typingTimer = setTimeout(() => {
            if (window.WebSocketClient && window.WebSocketClient.isConnected()) {
                window.WebSocketClient.send({
                    type: 'typing',
                    chat_id: ACTIVE_CHAT_ID,
                    is_typing: false
                });
            }
        }, 2000);
    }
    
    // Add typing indicator to chat
    function addTypingIndicator(userName) {
        // Remove existing typing indicator
        removeTypingIndicator();
        
        const typingHTML = `
            <div class="typing-indicator">
                <div class="typing-dots">
                    <span></span>
                    <span></span>
                    <span></span>
                </div>
                <span class="typing-text">${escapeHTML(userName)} در حال تایپ است...</span>
            </div>
        `;
        messageList.insertAdjacentHTML("beforeend", typingHTML);
        scrollToBottom();
    }
    
    function removeTypingIndicator() {
        const existingIndicator = messageList.querySelector('.typing-indicator');
        if (existingIndicator) {
            existingIndicator.remove();
        }
    }
    
    function clearReply() {
        currentReplyId = null;
        replyPreviewBanner.style.display = "none";
    }

    // --- Create Group Event Handlers ---
    if (createGroupBtn) {
        createGroupBtn.addEventListener("click", () => {
            createGroupModal.style.display = 'flex';
            loadUsersForGroup();
        });
    }
    
    // Create group form handler
    const createGroupForm = document.getElementById("create-group-form");
    if (createGroupForm) {
        createGroupForm.addEventListener("submit", handleCreateGroup);
    }
    
    // Create chat button handler
    const createChatBtn = document.getElementById("create-chat-btn");
    if (createChatBtn) {
        createChatBtn.addEventListener("click", () => {
            const createChatModal = document.getElementById("create-chat-modal");
            if (createChatModal) {
                createChatModal.style.display = 'flex';
                loadAllUsers();
            }
        });
    }
    
    // --- Context Menu Event Handlers ---
    if (contextMenu) {
        const replyBtn = document.getElementById("context-reply");
        const editBtn = document.getElementById("context-edit");
        const deleteBtn = document.getElementById("context-delete");
        const forwardBtn = document.createElement("li");
        forwardBtn.id = "context-forward";
        forwardBtn.innerHTML = '<i class="fa fa-share"></i> فوروارد';
        contextMenu.querySelector('ul').insertBefore(forwardBtn, deleteBtn);
        
        if (replyBtn) {
            replyBtn.addEventListener("click", () => {
                if (currentContextMenuMsgId) {
                    replyToMessage(currentContextMenuMsgId);
                    hideContextMenu();
                }
            });
        }
        
        if (editBtn) {
            editBtn.addEventListener("click", () => {
                if (currentContextMenuMsgId) {
                    editMessage(currentContextMenuMsgId);
                    hideContextMenu();
                }
            });
        }
        
        if (deleteBtn) {
            deleteBtn.addEventListener("click", () => {
                if (currentContextMenuMsgId) {
                    deleteMessage(currentContextMenuMsgId);
                    hideContextMenu();
                }
            });
        }

        forwardBtn.addEventListener("click", () => {
            if (currentContextMenuMsgId) {
                forwardMessage(currentContextMenuMsgId);
                hideContextMenu();
            }
        });
    }
    
    // --- Voice Recorder Event Handlers ---
    const sendVoiceBtn = document.getElementById("send-voice-btn");
    const rerecordVoiceBtn = document.getElementById("rerecord-voice-btn");
    
    if (sendVoiceBtn) {
        sendVoiceBtn.addEventListener("click", sendVoiceMessage);
    }
    
    if (rerecordVoiceBtn) {
        rerecordVoiceBtn.addEventListener("click", () => {
            const modal = document.getElementById("voice-recorder-modal");
            const recorderDisplay = document.getElementById("recorder-display");
            const playerDisplay = document.getElementById("player-display");
            
            if (modal && recorderDisplay && playerDisplay) {
                recorderDisplay.style.display = "block";
                playerDisplay.style.display = "none";
                modal.style.display = "none";
            }
        });
    }
    
    // Start chat button handler
    const startChatBtn = document.getElementById("start-chat-btn");
    if (startChatBtn) {
        startChatBtn.addEventListener("click", handleStartChat);
    }
    
    // Add selected members button handler
    const addSelectedMembersBtn = document.getElementById("add-selected-members-btn");
    if (addSelectedMembersBtn) {
        addSelectedMembersBtn.addEventListener("click", handleAddSelectedMembers);
    }
    
    // --- Chat List Update Functions ---
    window.updateChatListPreview = function(message) {
        // Find the chat item in the sidebar
        let chatItem = null;
        let chatId = '';
        
        if (message.group_id) {
            chatId = 'g_' + message.group_id;
            chatItem = document.querySelector(`[data-chat-id="${chatId}"]`);
        } else {
            // For user chats, determine the chat ID
            const currentUserId = CURRENT_USER_ID;
            if (message.sender_id == currentUserId) {
                chatId = 'u_' + message.receiver_id;
            } else {
                chatId = 'u_' + message.sender_id;
            }
            chatItem = document.querySelector(`[data-chat-id="${chatId}"]`);
        }
        
        if (chatItem) {
            // Update the preview text
            const previewElement = chatItem.querySelector('.chat-preview');
            if (previewElement) {
                let previewText = message.message_content || 'فایل';
                if (previewText.length > 25) {
                    previewText = previewText.substring(0, 25) + '...';
                }
                previewElement.textContent = previewText;
            }
            
            // Move this chat to the top
            const chatList = chatItem.parentElement;
            if (chatList && chatItem !== chatList.firstElementChild) {
                chatList.insertBefore(chatItem, chatList.firstElementChild);
            }
        }
    };

    // Update unread count for chat items
    window.updateUnreadCount = function(chatId, increment = 1) {
        const chatItem = document.querySelector(`[data-chat-id="${chatId}"]`);
        if (chatItem) {
            let unreadBadge = chatItem.querySelector('.unread-badge');
            if (!unreadBadge) {
                unreadBadge = document.createElement('span');
                unreadBadge.className = 'unread-badge';
                chatItem.appendChild(unreadBadge);
            }
            
            const currentCount = parseInt(unreadBadge.textContent) || 0;
            const newCount = currentCount + increment;
            
            if (newCount > 0) {
                unreadBadge.textContent = newCount;
                unreadBadge.style.display = 'block';
            } else {
                unreadBadge.style.display = 'none';
            }
        }
    };
    
    // --- Initializations ---
    if (ACTIVE_CHAT_ID) {
        scrollToBottom();
        // WebSocket connection is now handled by ws-client.js
        messageInput.focus();
    }
    
    // Edit modal save functionality
    const editModalSave = document.getElementById("edit-modal-save");
    if (editModalSave) {
        editModalSave.addEventListener("click", async () => {
            const textarea = document.getElementById("edit-modal-textarea");
            if (!textarea || !currentEditingMsgId) return;
            
            const newContent = textarea.value.trim();
            if (!newContent) {
                alert("پیام نمی‌تواند خالی باشد");
                return;
            }
            
            const formData = new FormData();
            formData.append("action", "edit_message");
            formData.append("message_id", currentEditingMsgId);
            formData.append("message_content", newContent);
            
            try {
                const response = await fetch("messages.php", { method: "POST", body: formData });
                const result = await response.json();
                
                if (result.success) {
                    // Update message in DOM
                    const messageElement = document.getElementById(`message-${currentEditingMsgId}`);
                    if (messageElement) {
                        const bubble = messageElement.querySelector('.message-bubble');
                        const content = messageElement.querySelector('.message-content');
                        const meta = messageElement.querySelector('.message-meta');
                        
                        if (bubble) bubble.dataset.content = newContent;
                        if (content) content.innerHTML = nl2br(escapeHTML(newContent));
                        if (meta && !meta.querySelector('.edited-label')) {
                            const editedLabel = document.createElement('span');
                            editedLabel.className = 'edited-label';
                            editedLabel.textContent = 'ویرایش شده';
                            meta.prepend(editedLabel);
                        }
                    }
                    
                    // Close modal
                    editModal.style.display = 'none';
                    currentEditingMsgId = null;
                } else {
                    alert("خطا در ویرایش پیام: " + (result.error || 'خطای ناشناخته'));
                }
            } catch (error) {
                console.error("Edit message error:", error);
                alert("خطا در برقراری ارتباط با سرور");
            }
        });
    }
    
    // Generic modal close functionality
    document.addEventListener('click', (e) => {
        if (e.target.matches('.modal')) {
            e.target.style.display = 'none';
        }
        if (e.target.matches('[data-close-modal]')) {
            const modalId = e.target.getAttribute('data-close-modal');
            document.getElementById(modalId).style.display = 'none';
        }
    });
    
    // Close emoji picker when clicking outside
    document.addEventListener('click', (e) => {
        const emojiPicker = document.getElementById("emoji-picker");
        if (emojiPicker && !emojiPicker.contains(e.target) && !e.target.matches('#emoji-btn')) {
            emojiPicker.style.display = 'none';
        }
    });
    
    // Mobile menu toggle
    const mobileMenuToggle = document.getElementById("mobile-menu-toggle");
    if (mobileMenuToggle) {
        mobileMenuToggle.addEventListener("click", () => {
            const sidebar = document.querySelector(".sidebar");
            if (sidebar) {
                sidebar.classList.toggle("show");
            }
        });
    }
    
    // Close sidebar when clicking outside on mobile
    document.addEventListener('click', (e) => {
        const sidebar = document.querySelector(".sidebar");
        const mobileMenuToggle = document.getElementById("mobile-menu-toggle");
        
        if (sidebar && sidebar.classList.contains("show") && 
            !sidebar.contains(e.target) && 
            !mobileMenuToggle.contains(e.target)) {
            sidebar.classList.remove("show");
        }
    });

    // تابع فوروارد پیام
    async function forwardMessage(messageId) {
        const messageElement = document.getElementById(`message-${messageId}`);
        if (!messageElement) return;
        
        const modal = document.getElementById("forward-message-modal");
        if (!modal) return;
        
        // پر کردن اطلاعات پیام در مودال
        const bubble = messageElement.querySelector('.message-bubble');
        const content = bubble.dataset.content || 'فایل';
        const senderName = messageElement.querySelector('.sender-name')?.textContent || 'شما';
        
        modal.querySelector('#forward-message-preview').innerHTML = `
            <div class="forward-preview">
                <div class="forward-sender">${escapeHTML(senderName)}</div>
                <div class="forward-content">${escapeHTML(content)}</div>
            </div>
        `;
        
        // بارگذاری لیست چت‌ها
        try {
            const formData = new FormData();
            formData.append("action", "get_chats_for_forward");
            
            const response = await fetch("messages.php", { method: "POST", body: formData });
            const result = await response.json();
            
            if (result.success) {
                const chatList = modal.querySelector('#forward-chat-list');
                chatList.innerHTML = result.chats.map(chat => `
                    <div class="chat-selection-item">
                        <input type="radio" name="selected-chat" id="forward-chat-${chat.id}" value="${chat.id}" class="chat-radio">
                        <label for="forward-chat-${chat.id}">
                            <img src="${escapeHTML(chat.avatar)}" alt="avatar" class="chat-avatar">
                            <span>${escapeHTML(chat.name)}</span>
                        </label>
                    </div>
                `).join('');
                
                modal.style.display = 'flex';
            } else {
                alert("خطا در بارگذاری لیست چت‌ها: " + (result.error || 'خطای ناشناخته'));
            }
        } catch (error) {
            console.error("Load chats for forward error:", error);
            alert("خطا در برقراری ارتباط با سرور");
        }
    }

    // تابع ارسال پیام فوروارد شده
    async function sendForwardedMessage() {
        const selectedChat = document.querySelector('#forward-chat-list input[name="selected-chat"]:checked');
        if (!selectedChat) {
            alert("لطفاً یک چت انتخاب کنید");
            return;
        }
        
        const chatId = selectedChat.value;
        const messageId = currentContextMenuMsgId;
        
        const formData = new FormData();
        formData.append("action", "forward_message");
        formData.append("chat_id", chatId);
        formData.append("message_id", messageId);
        
        try {
            const response = await fetch("messages.php", { method: "POST", body: formData });
            const result = await response.json();
            
            if (result.success) {
                alert("پیام با موفقیت فوروارد شد");
                document.getElementById("forward-message-modal").style.display = 'none';
            } else {
                alert("خطا در فوروارد پیام: " + (result.error || 'خطای ناشناخته'));
            }
        } catch (error) {
            console.error("Forward message error:", error);
            alert("خطا در برقراری ارتباط با سرور");
        }
    }
});