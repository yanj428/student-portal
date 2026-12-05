      <header class="topbar">
        <div class="user-block">
          <div class="user-info">
            <span class="user-name" id="user-name"><?= e($student['fullName']) ?></span>
            <span class="user-meta" id="user-grade"><?= e($student['gradeLabel']) ?></span>
          </div>
          <div class="avatar" id="user-avatar"><?= e(mb_substr($student['firstName'], 0, 1) . mb_substr($student['lastName'], 0, 1)) ?></div>
        </div>
      </header>
