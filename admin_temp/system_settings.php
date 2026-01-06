</div>
                    
                    <div class="form-group">
                        <label class="form-label required">Application Number Suffix</label>
                        <input type="text" name="application_number_suffix" class="form-input" 
                               value="<?php echo htmlspecialchars($application_number_suffix); ?>" 
                               maxlength="5" required>
                        <div class="form-help">Suffix added to application numbers (e.g., "A" for 2025-00001A)</div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">
                            <div class="form-checkbox">
                                <input type="checkbox" name="email_notifications_enabled" <?php echo $email_notifications_enabled == '1' ? 'checked' : ''; ?>>
                                <span>Enable Email Notifications</span>
                            </div>
                        </label>
                        <div class="form-help">Send automated emails for application updates and admissions</div>
                    </div>
                </div>
                
                <div style="margin-top: 20px;">
                    <button type="submit" class="btn btn-success">💾 Save Admission Settings</button>
                </div>
            </form>
        </div>
        
        <div class="content-section">
            <div class="section-header">
                <div class="section-title">📝 Entrance Exam Settings</div>
            </div>
            
            <div class="warning-box">
                <div class="warning-box-title">⚠️ Important Notice</div>
                <div class="warning-box-text">
                    This is the default passing threshold. Individual colleges can override this in the Exam Configuration module.
                </div>
            </div>
            
            <form method="POST" action="">
                <input type="hidden" name="action" value="update_exam_settings">
                
                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label required">Default Exam Passing Threshold (%)</label>
                        <input type="number" name="exam_passing_threshold" class="form-input" 
                               value="<?php echo htmlspecialchars($exam_passing_threshold); ?>" 
                               min="0" max="100" step="0.01" required>
                        <div class="form-help">Minimum percentage to pass the entrance examination (0-100)</div>
                    </div>
                </div>
                
                <div style="margin-top: 20px;">
                    <button type="submit" class="btn btn-success">💾 Save Exam Settings</button>
                </div>
            </form>
        </div>
        
        <div class="content-section">
            <div class="section-header">
                <div class="section-title">📧 Email Configuration</div>
            </div>
            
            <div class="warning-box">
                <div class="warning-box-title">🔒 Security Notice</div>
                <div class="warning-box-text">
                    For security reasons, email settings should be configured directly in the config.php file. 
                    Current values are displayed from config.php constants.
                </div>
            </div>
            
            <form method="POST" action="">
                <input type="hidden" name="action" value="update_email_settings">
                
                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label">Mail Host</label>
                        <input type="text" name="mail_host" class="form-input" 
                               value="<?php echo defined('MAIL_HOST') ? htmlspecialchars(MAIL_HOST) : ''; ?>" 
                               placeholder="mail.example.com">
                        <div class="form-help">SMTP server hostname</div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Mail User</label>
                        <input type="text" name="mail_user" class="form-input" 
                               value="<?php echo defined('MAIL_USER') ? htmlspecialchars(MAIL_USER) : ''; ?>" 
                               placeholder="noreply@example.com">
                        <div class="form-help">SMTP username/email</div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Mail Password</label>
                        <input type="password" name="mail_pass" class="form-input" 
                               placeholder="••••••••">
                        <div class="form-help">SMTP password (leave blank to keep current)</div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">From Name</label>
                        <input type="text" name="mail_from_name" class="form-input" 
                               value="<?php echo defined('SITE_NAME') ? htmlspecialchars(SITE_NAME) : ''; ?>" 
                               placeholder="Student Management System">
                        <div class="form-help">Sender name for emails</div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">From Email</label>
                        <input type="email" name="mail_from_email" class="form-input" 
                               value="<?php echo defined('MAIL_USER') ? htmlspecialchars(MAIL_USER) : ''; ?>" 
                               placeholder="noreply@example.com">
                        <div class="form-help">Reply-to email address</div>
                    </div>
                </div>
                
                <div style="margin-top: 20px;">
                    <button type="submit" class="btn btn-warning">⚠️ Update Email Settings (Requires config.php modification)</button>
                </div>
            </form>
        </div>
        
        <div class="content-section">
            <div class="section-header">
                <div class="section-title">🔧 General System Settings</div>
            </div>
            
            <div class="info-box">
                <div class="info-box-title">ℹ️ Configuration Notice</div>
                <div class="info-box-text">
                    These core system settings are defined in config.php. Changes here will be logged but require manual config.php updates to take effect.
                </div>
            </div>
            
            <form method="POST" action="">
                <input type="hidden" name="action" value="update_general_settings">
                
                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label">Site Name</label>
                        <input type="text" name="site_name" class="form-input" 
                               value="<?php echo defined('SITE_NAME') ? htmlspecialchars(SITE_NAME) : ''; ?>" 
                               placeholder="Student Management System">
                        <div class="form-help">Display name for the system</div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Session Timeout (seconds)</label>
                        <input type="number" name="session_timeout" class="form-input" 
                               value="<?php echo defined('SESSION_TIMEOUT') ? SESSION_TIMEOUT : 3600; ?>" 
                               min="300" max="86400">
                        <div class="form-help">Auto-logout after inactivity (300-86400 seconds)</div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Max Login Attempts</label>
                        <input type="number" name="max_login_attempts" class="form-input" 
                               value="<?php echo defined('MAX_LOGIN_ATTEMPTS') ? MAX_LOGIN_ATTEMPTS : 5; ?>" 
                               min="3" max="10">
                        <div class="form-help">Maximum failed login attempts before lockout (3-10)</div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Login Lockout Time (seconds)</label>
                        <input type="number" name="login_lockout_time" class="form-input" 
                               value="<?php echo defined('LOGIN_LOCKOUT_TIME') ? LOGIN_LOCKOUT_TIME : 900; ?>" 
                               min="60" max="3600">
                        <div class="form-help">Account lockout duration after max attempts (60-3600 seconds)</div>
                    </div>
                </div>
                
                <div style="margin-top: 20px;">
                    <button type="submit" class="btn btn-warning">⚠️ Update General Settings (Requires config.php modification)</button>
                </div>
            </form>
        </div>
        
        <div class="content-section">
            <div class="section-header">
                <div class="section-title">📋 Custom Settings</div>
                <button class="btn btn-primary" onclick="openAddModal()">+ Add Custom Setting</button>
            </div>
            
            <div class="info-box">
                <div class="info-box-title">ℹ️ About Custom Settings</div>
                <div class="info-box-text">
                    Add custom configuration values that can be accessed throughout the system. Core settings cannot be deleted.
                </div>
            </div>
            
            <div class="table-container">
                <table>
                    <thead>
                        <tr>
                            <th>Setting Key</th>
                            <th>Current Value</th>
                            <th>Type</th>
                            <th>Description</th>
                            <th>Last Updated</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($custom_settings)): ?>
                            <?php foreach ($custom_settings as $setting): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($setting['setting_key']); ?></strong></td>
                                    <td>
                                        <?php 
                                        if ($setting['setting_type'] === 'boolean') {
                                            echo $setting['setting_value'] == '1' 
                                                ? '<span style="color: #28a745;">✓ Enabled</span>' 
                                                : '<span style="color: #dc3545;">✗ Disabled</span>';
                                        } else {
                                            $value = htmlspecialchars($setting['setting_value']);
                                            echo strlen($value) > 50 ? substr($value, 0, 50) . '...' : $value;
                                        }
                                        ?>
                                    </td>
                                    <td><span class="badge <?php echo $setting['setting_type']; ?>"><?php echo strtoupper($setting['setting_type']); ?></span></td>
                                    <td style="max-width: 300px;"><?php echo htmlspecialchars($setting['description'] ?? 'No description'); ?></td>
                                    <td><?php echo date('M d, Y g:i A', strtotime($setting['updated_at'])); ?></td>
                                    <td>
                                        <div class="action-buttons">
                                            <button class="btn btn-sm btn-primary" onclick='openEditModal(<?php echo json_encode($setting); ?>)'>Edit</button>
                                            <button class="btn btn-sm btn-danger" onclick="confirmDelete(<?php echo $setting['id']; ?>, '<?php echo htmlspecialchars($setting['setting_key']); ?>')">Delete</button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="6" style="text-align: center; padding: 40px; color: #999;">
                                    <div style="font-size: 48px; margin-bottom: 10px;">📋</div>
                                    <div>No custom settings configured yet. Click "Add Custom Setting" to create one.</div>
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        
        <div class="content-section">
            <div class="section-header">
                <div class="section-title">🔑 Core System Settings</div>
            </div>
            
            <div class="warning-box">
                <div class="warning-box-title">🔒 Protected Settings</div>
                <div class="warning-box-text">
                    These are core system settings that cannot be deleted. They are managed through dedicated configuration sections above.
                </div>
            </div>
            
            <div class="table-container">
                <table>
                    <thead>
                        <tr>
                            <th>Setting Key</th>
                            <th>Current Value</th>
                            <th>Type</th>
                            <th>Description</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($core_keys as $key): ?>
                            <?php if (isset($all_settings[$key])): $setting = $all_settings[$key]; ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($setting['setting_key']); ?></strong></td>
                                    <td>
                                        <?php 
                                        if ($setting['setting_type'] === 'boolean') {
                                            echo $setting['setting_value'] == '1' 
                                                ? '<span style="color: #28a745;">✓ Enabled</span>' 
                                                : '<span style="color: #dc3545;">✗ Disabled</span>';
                                        } else {
                                            echo htmlspecialchars($setting['setting_value']);
                                        }
                                        ?>
                                    </td>
                                    <td><span class="badge <?php echo $setting['setting_type']; ?>"><?php echo strtoupper($setting['setting_type']); ?></span></td>
                                    <td><?php echo htmlspecialchars($setting['description'] ?? 'Core system setting'); ?></td>
                                </tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    
    <!-- Add Custom Setting Modal -->
    <div id="addModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>➕ Add Custom Setting</h2>
                <button class="modal-close" onclick="closeAddModal()">&times;</button>
            </div>
            <form method="POST" action="">
                <input type="hidden" name="action" value="add_custom_setting">
                <div class="modal-body">
                    <div class="form-group">
                        <label class="form-label required">Setting Key</label>
                        <input type="text" name="setting_key" class="form-input" required 
                               placeholder="e.g., maintenance_mode, custom_feature_enabled">
                        <div class="form-help">Unique identifier for this setting (use underscore for spaces)</div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label required">Setting Type</label>
                        <select name="setting_type" class="form-select" required onchange="updateAddValueInput(this.value)">
                            <option value="text">Text</option>
                            <option value="number">Number</option>
                            <option value="boolean">Boolean</option>
                            <option value="json">JSON</option>
                        </select>
                        <div class="form-help">Data type for this setting</div>
                    </div>
                    
                    <div class="form-group" id="addValueGroup">
                        <label class="form-label required">Setting Value</label>
                        <input type="text" name="setting_value" class="form-input" required>
                        <div class="form-help">Initial value for this setting</div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Description</label>
                        <textarea name="description" class="form-textarea" 
                                  placeholder="Optional description of what this setting controls"></textarea>
                        <div class="form-help">Helpful description for administrators</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeAddModal()">Cancel</button>
                    <button type="submit" class="btn btn-success">✅ Add Setting</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- Edit Custom Setting Modal -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>✏️ Edit Custom Setting</h2>
                <button class="modal-close" onclick="closeEditModal()">&times;</button>
            </div>
            <form method="POST" action="">
                <input type="hidden" name="action" value="update_custom_setting">
                <input type="hidden" name="setting_id" id="edit_setting_id">
                <div class="modal-body">
                    <div class="form-group">
                        <label class="form-label">Setting Key</label>
                        <input type="text" id="edit_setting_key" class="form-input" readonly 
                               style="background: #f8f9fa; cursor: not-allowed;">
                        <div class="form-help">Setting key cannot be changed</div>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Setting Type</label>
                        <input type="text" id="edit_setting_type" class="form-input" readonly 
                               style="background: #f8f9fa; cursor: not-allowed;">
                        <div class="form-help">Setting type cannot be changed</div>
                    </div>
                    
                    <div class="form-group" id="editValueGroup">
                        <label class="form-label required">Setting Value</label>
                        <input type="text" name="setting_value" id="edit_setting_value" class="form-input" required>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Description</label>
                        <textarea name="description" id="edit_description" class="form-textarea"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="closeEditModal()">Cancel</button>
                    <button type="submit" class="btn btn-success">💾 Update Setting</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- Delete Confirmation Form -->
    <form id="deleteForm" method="POST" style="display: none;">
        <input type="hidden" name="action" value="delete_custom_setting">
        <input type="hidden" name="setting_id" id="delete_setting_id">
    </form>
    
    <script>
        function openAddModal() {
            document.getElementById('addModal').style.display = 'block';
        }
        
        function closeAddModal() {
            document.getElementById('addModal').style.display = 'none';
        }
        
        function updateAddValueInput(type) {
            const valueGroup = document.getElementById('addValueGroup');
            let html = '<label class="form-label required">Setting Value</label>';
            
            if (type === 'boolean') {
                html += `
                    <select name="setting_value" class="form-select" required>
                        <option value="1">Enabled (1)</option>
                        <option value="0">Disabled (0)</option>
                    </select>
                    <div class="form-help">Boolean true/false value</div>
                `;
            } else if (type === 'number') {
                html += `
                    <input type="number" name="setting_value" class="form-input" required step="any">
                    <div class="form-help">Numeric value (integers or decimals)</div>
                `;
            } else if (type === 'json') {
                html += `
                    <textarea name="setting_value" class="form-textarea" required placeholder='{"key": "value"}'></textarea>
                    <div class="form-help">Valid JSON format (e.g., {"enabled": true, "max": 100})</div>
                `;
            } else {
                html += `
                    <input type="text" name="setting_value" class="form-input" required>
                    <div class="form-help">Text string value</div>
                `;
            }
            
            valueGroup.innerHTML = html;
        }
        
        function openEditModal(setting) {
            document.getElementById('edit_setting_id').value = setting.id;
            document.getElementById('edit_setting_key').value = setting.setting_key;
            document.getElementById('edit_setting_type').value = setting.setting_type.toUpperCase();
            document.getElementById('edit_description').value = setting.description || '';
            
            const valueGroup = document.getElementById('editValueGroup');
            let html = '<label class="form-label required">Setting Value</label>';
            
            if (setting.setting_type === 'boolean') {
                html += `
                    <select name="setting_value" class="form-select" required>
                        <option value="1" ${setting.setting_value == '1' ? 'selected' : ''}>Enabled (1)</option>
                        <option value="0" ${setting.setting_value == '0' ? 'selected' : ''}>Disabled (0)</option>
                    </select>
                `;
            } else if (setting.setting_type === 'number') {
                html += `
                    <input type="number" name="setting_value" class="form-input" 
                           value="${setting.setting_value}" required step="any">
                `;
            } else if (setting.setting_type === 'json') {
                html += `
                    <textarea name="setting_value" class="form-textarea" required>${setting.setting_value}</textarea>
                `;
            } else {
                html += `
                    <input type="text" name="setting_value" class="form-input" 
                           value="${setting.setting_value}" required>
                `;
            }
            
            valueGroup.innerHTML = html;
            document.getElementById('editModal').style.display = 'block';
        }
        
        function closeEditModal() {
            document.getElementById('editModal').style.display = 'none';
        }
        
        function confirmDelete(id, key) {
            if (confirm(`Are you sure you want to delete the setting "${key}"?\n\n⚠️ This action cannot be undone.`)) {
                document.getElementById('delete_setting_id').value = id;
                document.getElementById('deleteForm').submit();
            }
        }
        
        // Close modals when clicking outside
        window.onclick = function(event) {
            if (event.target.classList.contains('modal')) {
                event.target.style.display = 'none';
            }
        }
        
        // Close modals with Escape key
        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape') {
                closeAddModal();
                closeEditModal();
            }
        });
    </script>
</body>
</html>