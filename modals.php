<!-- Context Menu -->
<div id="context-menu" class="context-menu" style="display:none;">
    <ul>
        <li id="context-reply"><i class="fa fa-reply"></i> پاسخ</li>
        <li id="context-edit"><i class="fa fa-pencil"></i> ویرایش</li>
        <li id="context-delete" class="danger"><i class="fa fa-trash"></i> حذف</li>
    </ul>
</div>

<!-- Edit Message Modal -->
<div id="edit-modal" class="modal" style="display:none;">
    <div class="modal-content">
        <span class="close-button" data-close-modal="edit-modal">&times;</span>
        <h2>ویرایش پیام</h2>
        <textarea id="edit-modal-textarea" rows="4" placeholder="متن جدید پیام را وارد کنید..."></textarea>
        <div style="margin-top: 15px; text-align: left;">
            <button id="edit-modal-save" class="btn-primary">ذخیره</button>
            <button data-close-modal="edit-modal" class="btn-secondary">لغو</button>
        </div>
    </div>
</div>

<!-- Create Group Modal -->
<div id="create-group-modal" class="modal" style="display:none;">
    <div class="modal-content">
        <span class="close-button" data-close-modal="create-group-modal">&times;</span>
        <h2>ایجاد گروه جدید</h2>
        <form id="create-group-form">
            <input type="text" id="group-name-input" placeholder="نام گروه" required>
            <div class="user-selection-list" id="group-members-list">
                <!-- User list will be populated by JS -->
            </div>
            <button type="submit">ایجاد گروه</button>
        </form>
    </div>
</div>

<!-- Chat Info / Group Management Modal -->
<div id="chat-info-modal" class="modal" style="display:none;">
    <div class="modal-content">
        <!-- Content will be populated by JS -->
    </div>
</div>

<!-- Emoji Picker Modal -->
<div id="emoji-picker" class="emoji-picker" style="display: none;">
    <!-- Emojis will be populated by JS -->
</div>

<!-- Voice Recorder Modal -->
<div id="voice-recorder-modal" class="modal" style="display:none;">
    <div class="modal-content voice-recorder-content">
        <span class="close-button" data-close-modal="voice-recorder-modal">&times;</span>
        <h2>ضبط صدا</h2>
        <div id="recorder-display">
            <button id="voice-record-control-btn" class="record-control-btn"><i class="fa fa-microphone"></i></button>
            <p id="voice-timer">00:00</p>
        </div>
        <div id="player-display" style="display: none;">
             <audio id="voice-player" controls></audio>
             <div class="player-actions">
                <button id="send-voice-btn" class="btn-primary">ارسال</button>
                <button id="rerecord-voice-btn" class="btn-secondary">ضبط مجدد</button>
             </div>
        </div>
    </div>
</div>

<!-- Add Member Modal -->
<div id="add-member-modal" class="modal" style="display:none;">
    <div class="modal-content">
        <span class="close-button" data-close-modal="add-member-modal">&times;</span>
        <h2>افزودن عضو جدید</h2>
        <div class="user-selection-list" id="add-member-users-list">
            <!-- User list will be populated by JS -->
        </div>
        <div style="margin-top: 15px; text-align: left;">
            <button id="add-selected-members-btn" class="btn-primary">افزودن اعضای انتخاب شده</button>
            <button data-close-modal="add-member-modal" class="btn-secondary">لغو</button>
        </div>
    </div>
</div>

<!-- Create New Chat Modal -->
<div id="create-chat-modal" class="modal" style="display:none;">
    <div class="modal-content">
        <span class="close-button" data-close-modal="create-chat-modal">&times;</span>
        <h2>ایجاد چت جدید</h2>
        <div class="user-selection-list" id="create-chat-users-list">
            <!-- User list will be populated by JS -->
        </div>
        <div style="margin-top: 15px; text-align: left;">
            <button id="start-chat-btn" class="btn-primary">شروع چت</button>
            <button data-close-modal="create-chat-modal" class="btn-secondary">لغو</button>
        </div>
    </div>
</div>
<!-- Forward Message Modal -->
<div id="forward-message-modal" class="modal" style="display:none;">
    <div class="modal-content">
        <span class="close-button" data-close-modal="forward-message-modal">&times;</span>
        <h2>فوروارد پیام</h2>
        <div id="forward-message-preview" class="forward-message-preview">
            <!-- Preview of the message to forward will be inserted here -->
        </div>
        <div class="chat-selection-list" id="forward-chat-list">
            <!-- List of chats to forward to will be populated by JS -->
        </div>
        <div style="margin-top: 15px; text-align: left;">
            <button id="send-forward-btn" class="btn-primary">ارسال</button>
            <button data-close-modal="forward-message-modal" class="btn-secondary">لغو</button>
        </div>
    </div>
</div>