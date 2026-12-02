import { h } from '@stencil/core';
import { sanitizeHtml } from '../../utils/sanitize-html';
export class FeedbackModal {
  constructor() {
    // Not @State: nothing in render() reads it, so a plain property avoids a
    // re-render every time the config fetch resolves.
    this.feedbackEventsEnabled = false;
    this.shouldFocusPositionCapture = false;
    // Track the history entry pushed while the modal is open
    this.historyEntryPushed = false;
    this.historyEntryId = `pushfeedback-${Date.now()}-${Math.random().toString(36).slice(2)}`;
    // Element that had focus before the modal opened, so it can be restored on close
    this.previouslyFocused = null;
    this.handleKeyDown = (event) => {
      if (this.positioningScreenshot && !this.showModal) {
        if (event.key === 'Escape' && this.escapeClose) {
          event.preventDefault();
          this.cancelScreenshotPositioning();
        }
        return;
      }
      // The canvas editor renders its own overlay and handles its own keys
      if (!this.showModal || this.embedded || this.showCanvasEditor) {
        return;
      }
      if (event.key === 'Escape' && this.escapeClose) {
        event.preventDefault();
        // Escape is an accidental-dismissal path like clicking outside, so keep
        // whatever the user already typed
        this.doClose(!this.formSuccess);
        return;
      }
      if (event.key === 'Tab') {
        this.trapFocus(event);
      }
    };
    this.handlePopState = () => {
      var _a;
      // Back button pressed while the form or positioning controls are open:
      // close them and consume our entry.
      if (this.historyEntryPushed) {
        // popstate exposes the destination entry. Keep this widget open if its
        // entry is still in the stack (for example, Back closed a newer widget).
        const activeEntries = (_a = history.state) === null || _a === void 0 ? void 0 : _a.pushfeedbackModalEntries;
        if (Array.isArray(activeEntries) && activeEntries.includes(this.historyEntryId)) {
          return;
        }
        this.historyEntryPushed = false;
        if (this.showModal || this.positioningScreenshot) {
          this.positioningScreenshot = false;
          this.close();
        }
      }
    };
    this.onScrollDebounced = () => {
      clearTimeout(this.scrollTimeout);
      this.scrollTimeout = setTimeout(() => {
        document.documentElement.classList.remove('feedback-modal-screenshot-closing');
        document.documentElement.style.top = '';
        window.removeEventListener('scroll', this.onScrollDebounced);
      }, 200);
    };
    this.handleSubmit = async (event) => {
      event.preventDefault();
      if (this.isEmailRequired && !this.formEmail) {
        return;
      }
      this.resetOverflow();
      this.showScreenshotMode = false;
      this.showScreenshotTopBar = false;
      this.showModal = false;
      this.sending = true;
      try {
        // Get reCAPTCHA token if enabled
        let recaptchaToken = null;
        if (this.recaptchaEnabled) {
          recaptchaToken = await this.getRecaptchaToken();
          if (!recaptchaToken) {
            // If reCAPTCHA is enabled but token retrieval failed, show error
            this.formSuccess = false;
            this.formError = true;
            this.formErrorStatus = 500;
            this.sending = false;
            this.showModal = true;
            return;
          }
        }
        const body = Object.assign({ url: window.location.href, message: this.formMessage, email: this.formEmail, project: this.project, screenshot: this.encodedScreenshot, rating: this.selectedRating, ratingMode: this.ratingMode, metadata: this.metadata, verification: this.formVerification, session: localStorage.getItem('pushfeedback_sessionid') || '' }, (recaptchaToken && { recaptchaToken }));
        const headers = {
          'Content-Type': 'application/json',
        };
        if (this.apiKey) {
          headers['Authorization'] = `Api-Key ${this.apiKey}`;
        }
        const res = await fetch('https://app.pushfeedback.com/api/v1/feedback/', {
          method: 'POST',
          body: JSON.stringify(body),
          headers,
        });
        if (res.status === 201) {
          const feedback_with_id = Object.assign(Object.assign({}, body), { id: await res.json() });
          this.emitFeedbackSent(feedback_with_id);
          this.formSuccess = true;
          this.formError = false;
        }
        else {
          const errorText = await res.text();
          const response = {
            status: res.status,
            message: errorText,
          };
          this.emitFeedbackError(response);
          this.formSuccess = false;
          this.formError = true;
          this.formErrorStatus = res.status;
        }
      }
      catch (error) {
        const response = {
          status: 500,
          message: error,
        };
        this.emitFeedbackError(response);
        this.formSuccess = false;
        this.formError = true;
        this.formErrorStatus = 500;
      }
      finally {
        this.sending = false;
        this.showModal = true;
      }
    };
    this.close = () => {
      this.doClose(false);
    };
    // Closing by clicking outside keeps the typed input, so an accidental
    // click does not throw away a half-written message or screenshot
    this.handleOverlayClick = () => {
      this.doClose(!this.formSuccess);
    };
    this.doClose = (preserveInput) => {
      this.isAnimating = false;
      this.popHistoryEntry();
      setTimeout(() => {
        this.sending = false;
        this.showModal = false;
        this.showScreenshotMode = false;
        this.showScreenshotTopBar = false;
        this.positioningScreenshot = false;
        this.hasSelectedElement = false;
        // Remove highlight from ALL selected elements
        document.querySelectorAll('.feedback-modal-element-selected').forEach((el) => {
          el.classList.remove('feedback-modal-element-selected');
        });
        // Reset form states
        this.formSuccess = false;
        this.formError = false;
        this.formErrorStatus = 500;
        if (!preserveInput) {
          this.encodedScreenshot = null;
          this.formMessage = '';
          this.formEmail = '';
          // The rating and the privacy checkbox are part of the same in-progress
          // input. Leaving the rating set meant reopening the modal showed the
          // previous session's choice still highlighted, and submitting then sent
          // that stale rating instead of one chosen for this submission.
          this.selectedRating = this.initialRating();
          this.isPrivacyChecked = false;
        }
        this.resetOverflow();
        this.restoreFocus();
      }, 200);
    };
    // Handle screenshot events from canvas editor
    this.handleScreenshotReady = (event) => {
      this.encodedScreenshot = event.detail.screenshot;
      this.positioningScreenshot = false;
      this.showModal = true;
      this.takingScreenshot = false;
      this.showCanvasEditor = false;
      this.autoStartCapture = false;
      this.focusModal();
    };
    this.handleScreenshotCancelled = () => {
      this.positioningScreenshot = false;
      this.showModal = true;
      this.takingScreenshot = false;
      this.showCanvasEditor = false;
      this.autoStartCapture = false;
      // Focus was inside the editor that just went away, so bring it back to the
      // form rather than letting it fall to the top of the page
      this.focusModal();
    };
    this.handleScreenshotError = (event) => {
      console.error('Screenshot error:', event.detail.error);
      // Store error message to display in feedback modal
      this.screenshotError = event.detail.error;
      this.showScreenshotError = true;
      // Close canvas editor and return to feedback modal
      this.positioningScreenshot = false;
      this.showModal = true;
      this.takingScreenshot = false;
      this.showCanvasEditor = false;
      this.autoStartCapture = false;
      this.focusModal();
      // Auto-hide error after 8 seconds
      setTimeout(() => {
        this.showScreenshotError = false;
      }, 8000);
    };
    // Trigger screenshot capture
    this.openScreenShot = () => {
      if (this.embedded || this.screenshotPositioning) {
        this.showModal = false;
        this.positioningScreenshot = true;
        this.shouldFocusPositionCapture = true;
        return;
      }
      this.startScreenshotCapture();
    };
    this.startScreenshotCapture = () => {
      this.positioningScreenshot = false;
      this.showModal = false;
      this.takingScreenshot = true;
      this.autoStartCapture = true; // Auto-start new screenshot
      this.showCanvasEditor = true;
    };
    this.cancelScreenshotPositioning = () => {
      this.positioningScreenshot = false;
      this.showModal = true;
      requestAnimationFrame(() => { var _a; return (_a = this.screenshotButtonRef) === null || _a === void 0 ? void 0 : _a.focus(); });
    };
    // Open canvas editor for existing screenshot
    this.openCanvasEditor = (event) => {
      if (event) {
        event.stopPropagation();
      }
      this.showModal = false;
      this.autoStartCapture = false; // Don't auto-start, just edit existing
      this.showCanvasEditor = true;
    };
    this.sending = false;
    this.formMessage = '';
    this.formEmail = '';
    this.formSuccess = false;
    this.formVerification = '';
    this.formError = false;
    this.formErrorStatus = 500;
    this.encodedScreenshot = undefined;
    this.isPrivacyChecked = false;
    this.whitelabel = false;
    this.selectedRating = -1;
    this.overlayVisible = false;
    this.isAnimating = false;
    this.recaptchaEnabled = false;
    this.recaptchaSiteKey = null;
    this.takingScreenshot = false;
    this.showScreenshotError = false;
    this.screenshotError = '';
    this.showCanvasEditor = false;
    this.autoStartCapture = false;
    this.positioningScreenshot = false;
    this.apiKey = '';
    this.customFont = false;
    this.emailAddress = '';
    this.hideEmail = false;
    this.isEmailRequired = false;
    this.ratingMode = 'thumbs';
    this.hasSelectedElement = false;
    this.hidePrivacyPolicy = true;
    this.hideRating = false;
    this.hideScreenshotButton = false;
    this.screenshotPositioning = false;
    this.project = '';
    this.showScreenshotMode = false;
    this.showScreenshotTopBar = false;
    this.showModal = false;
    this.rating = undefined;
    this.metadata = undefined;
    this.fetchData = true;
    this.embedded = false;
    this.clickOutsideClose = true;
    this.historyClose = true;
    this.escapeClose = true;
    this.emailPlaceholder = 'Email address (optional)';
    this.errorMessage = 'Please try again later.';
    this.errorMessage401 = 'This project requires a valid API key to submit feedback. Check the api-key attribute.';
    this.errorMessage403 = 'The request URL does not match the one defined in PushFeedback for this project.';
    this.errorMessage404 = 'We could not find the provided project ID in PushFeedback.';
    this.messagePlaceholder = 'Share your thoughts...';
    this.footerText = '';
    this.modalPosition = 'center';
    this.modalTitle = 'Share your feedback';
    this.modalTitleError = 'Oops!';
    this.modalTitleSuccess = 'Thanks for your feedback!';
    this.privacyPolicyText = "I have read and expressly consent to the terms of the <a href='https://pushfeedback.com/privacy'>Privacy Policy</a>.";
    this.ratingPlaceholder = 'Was this page helpful?';
    this.ratingStarsPlaceholder = 'How would you rate this page?';
    this.sendButtonText = 'Send';
    this.closeButtonLabel = 'Close feedback form';
    this.ratingPositiveLabel = 'Yes';
    this.ratingNegativeLabel = 'No';
    this.ratingStarLabel = 'Rate {rating} out of 5';
    this.successMessage = '';
    this.recaptchaText = 'This form is protected by reCAPTCHA and the Google <a href="https://policies.google.com/privacy" target="_blank" rel="noopener noreferrer">Privacy Policy</a> and <a href="https://policies.google.com/terms" target="_blank" rel="noopener noreferrer">Terms of Service</a> apply.';
    this.screenshotAttachedText = 'Screenshot attached';
    this.screenshotButtonText = 'Add a screenshot';
    this.screenshotTakingText = 'Taking screenshot...';
    this.screenshotPositioningText = 'Scroll to the area you want to capture.';
    this.screenshotPositioningCaptureText = 'Capture this view';
    this.screenshotPositioningCancelText = 'Cancel';
    this.screenshotEditTextButtonText = 'Edit text';
    this.screenshotEditorTitle = 'Edit screenshot';
    this.screenshotEditorCancelText = 'Cancel';
    this.screenshotEditorSaveText = 'Save';
    this.screenshotSizeLabelText = 'Size:';
    this.screenshotBorderLabelText = 'Border:';
    this.screenshotEditTextPromptText = 'Edit text:';
    this.screenshotErrorGeneral = 'Failed to capture screenshot.';
    this.screenshotErrorPermission = 'Permission denied. Please allow screen sharing to take screenshots.';
    this.screenshotErrorNotSupported = 'Screen capture is not supported in this browser.';
    this.screenshotErrorNotFound = 'No screen sources available for capture.';
    this.screenshotErrorCancelled = 'Screenshot capture was cancelled.';
    this.screenshotErrorBrowserNotSupported = 'Your browser does not support screen capture. Please use a browser like Chrome, Firefox, or Safari on desktop.';
    this.screenshotErrorUnexpected = 'An unexpected error occurred. Please try again.';
  }
  handleShowModalChange(showModal) {
    if (showModal) {
      this.positioningScreenshot = false;
      this.shouldFocusPositionCapture = false;
    }
  }
  connectedCallback() {
    window.addEventListener('popstate', this.handlePopState);
    document.addEventListener('keydown', this.handleKeyDown);
  }
  disconnectedCallback() {
    window.removeEventListener('popstate', this.handlePopState);
    document.removeEventListener('keydown', this.handleKeyDown);
  }
  // Keeps Tab cycling inside the dialog while it is open
  trapFocus(event) {
    var _a, _b;
    const focusable = this.getFocusableElements();
    if (focusable.length === 0) {
      return;
    }
    const first = focusable[0];
    const last = focusable[focusable.length - 1];
    const active = (_a = this.modalContent) === null || _a === void 0 ? void 0 : _a.getRootNode();
    const current = active === null || active === void 0 ? void 0 : active.activeElement;
    if (current === this.modalContent) {
      // Focus is on the dialog container itself (where it lands on open).
      // Tab falls through to the first control natively; Shift+Tab would
      // escape the dialog, so wrap it to the last one.
      if (event.shiftKey) {
        event.preventDefault();
        last.focus();
      }
    }
    else if (event.shiftKey && current === first) {
      event.preventDefault();
      last.focus();
    }
    else if (!event.shiftKey && current === last) {
      event.preventDefault();
      first.focus();
    }
    else if (!current || !((_b = this.modalContent) === null || _b === void 0 ? void 0 : _b.contains(current))) {
      // Focus escaped the dialog (or never entered it) - pull it back in
      event.preventDefault();
      first.focus();
    }
  }
  // offsetParent is not usable here: it is null for `position: fixed` elements
  // even when they are perfectly visible, and it is non-null for
  // `visibility: hidden` ones, which cannot be focused. getClientRects covers
  // display:none and detached nodes, so visibility is the only extra check.
  isFocusable(el) {
    if (el.hidden || el.getClientRects().length === 0) {
      return false;
    }
    return getComputedStyle(el).visibility !== 'hidden';
  }
  getFocusableElements() {
    if (!this.modalContent) {
      return [];
    }
    const selector = 'a[href], button:not([disabled]), textarea:not([disabled]), input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])';
    return Array.from(this.modalContent.querySelectorAll(selector)).filter((el) => this.isFocusable(el));
  }
  // Moves focus to the dialog container once it has rendered, so screen readers
  // announce the dialog title rather than jumping straight to the first control
  focusModal() {
    requestAnimationFrame(() => {
      if (this.modalContent) {
        this.modalContent.focus();
      }
    });
  }
  restoreFocus() {
    const target = this.previouslyFocused;
    this.previouslyFocused = null;
    if (target && typeof target.focus === 'function' && target.isConnected) {
      target.focus();
    }
  }
  // The rating the widget starts from. Closing restores this rather than
  // blanking to neutral, so a consumer's configured `rating` default survives
  // the modal being closed and reopened.
  initialRating() {
    if (this.ratingMode == 'thumbs' && this.rating == 0) {
      return 5;
    }
    if (this.rating) {
      return this.rating;
    }
    return -1;
  }
  componentWillLoad() {
    if (this.fetchData)
      this.fetchProjectData();
    this.formEmail = this.emailAddress;
    this.selectedRating = this.initialRating();
    // Automatically show modal when embedded
    if (this.embedded) {
      this.showModal = true;
    }
  }
  /**
   * Emit feedbackSent, when the project's plan includes JavaScript events.
   *
   * Events are a delivery channel like Slack or a webhook, so they follow the
   * same rule: the service decides, the widget displays the answer. Submitting
   * feedback itself is never gated - only whether the page is told about it.
   */
  emitFeedbackSent(feedback) {
    if (!this.feedbackEventsEnabled) {
      return;
    }
    this.feedbackSent.emit({ feedback });
  }
  emitFeedbackError(error) {
    if (!this.feedbackEventsEnabled) {
      return;
    }
    this.feedbackError.emit({ error });
  }
  async fetchProjectData() {
    try {
      // Public config endpoint: never send the API key here, it is only
      // needed (and only allowed to travel) on the feedback POST
      const response = await fetch('https://app.pushfeedback.com/api/v1/projects/' + this.project + '/');
      // fetch only rejects on network errors, so an error status has to be
      // checked explicitly: an error body must never be read as a capability.
      if (!response.ok) {
        this.feedbackEventsEnabled = false;
        return;
      }
      const data = await response.json();
      this.whitelabel = data.whitelabel;
      this.recaptchaEnabled = data.recaptcha_enabled || false;
      this.recaptchaSiteKey = data.recaptcha_site_key || null;
      // The service decides which capabilities the project has; the widget
      // only renders the answer. Missing or unparsable config leaves events
      // off rather than on, so a failed request cannot grant a feature.
      this.feedbackEventsEnabled =
        Array.isArray(data.features) && data.features.includes('feedback_events');
      // Load reCAPTCHA script if enabled
      if (this.recaptchaEnabled && this.recaptchaSiteKey) {
        this.loadRecaptchaScript();
      }
    }
    catch (error) {
      console.log(error);
    }
  }
  loadRecaptchaScript() {
    // Check if script already loaded
    if (document.querySelector('script[src*="google.com/recaptcha"]')) {
      return;
    }
    const script = document.createElement('script');
    script.src = `https://www.google.com/recaptcha/api.js?render=${this.recaptchaSiteKey}`;
    script.async = true;
    script.defer = true;
    document.head.appendChild(script);
  }
  async getRecaptchaToken() {
    if (!this.recaptchaEnabled || !this.recaptchaSiteKey) {
      return null;
    }
    try {
      // Wait for grecaptcha to be available
      let attempts = 0;
      while (!window['grecaptcha'] && attempts < 50) {
        await new Promise((resolve) => setTimeout(resolve, 100));
        attempts++;
      }
      if (!window['grecaptcha']) {
        console.error('reCAPTCHA script not loaded');
        return null;
      }
      // Use ready() to ensure grecaptcha is fully initialized before executing
      return await new Promise((resolve, reject) => {
        window['grecaptcha'].ready(async () => {
          try {
            const token = await window['grecaptcha'].execute(this.recaptchaSiteKey, {
              action: 'submit_feedback',
            });
            resolve(token);
          }
          catch (error) {
            console.error('reCAPTCHA execution error:', error);
            reject(error);
          }
        });
      });
    }
    catch (error) {
      console.error('reCAPTCHA error:', error);
      return null;
    }
  }
  resetOverflow() {
    // Just clean up any stray classes, don't add/remove during screenshot
    document.documentElement.classList.remove('feedback-modal-screenshot-open');
    document.documentElement.classList.remove('feedback-modal-screenshot-open--scroll');
    document.documentElement.classList.remove('feedback-modal-screenshot-closing');
  }
  handleMessageInput(event) {
    this.formMessage = event.target.value;
  }
  handleEmailInput(event) {
    this.formEmail = event.target.value;
  }
  popHistoryEntry() {
    if (this.historyEntryPushed) {
      this.historyEntryPushed = false;
      history.back();
    }
  }
  handleCheckboxChange(event) {
    this.isPrivacyChecked = event.target.checked;
  }
  handleVerification(event) {
    this.formVerification = event.target.value;
  }
  handleRatingChange(newRating) {
    this.selectedRating = newRating;
  }
  render() {
    const showScreenshotPositioner = this.positioningScreenshot && !this.showModal;
    const preserveEmbeddedLayout = this.embedded &&
      !this.showModal &&
      (this.positioningScreenshot || this.takingScreenshot || this.showCanvasEditor);
    return (h("div", { class: `feedback-modal-wrapper ${this.customFont ? 'feedback-modal-wrapper--custom-font' : ''} ${this.embedded ? 'feedback-modal-wrapper--embedded' : ''}`, part: "wrapper" }, showScreenshotPositioner && (h("div", { class: "screenshot-positioner", part: "screenshot-positioner", ref: (el) => {
        this.positionerRef = el;
        el === null || el === void 0 ? void 0 : el.setAttribute('popover', 'manual');
      }, role: "dialog", "aria-modal": "false", "aria-labelledby": "screenshot-positioner-message" }, h("div", { id: "screenshot-positioner-message", class: "screenshot-positioner-message", part: "screenshot-positioner-message" }, h("svg", { "aria-hidden": "true", width: "20", height: "20", viewBox: "0 0 24 24", fill: "none", stroke: "currentColor", "stroke-width": "2", "stroke-linecap": "round", "stroke-linejoin": "round" }, h("path", { d: "M8 3H5a2 2 0 0 0-2 2v3" }), h("path", { d: "M16 3h3a2 2 0 0 1 2 2v3" }), h("path", { d: "M8 21H5a2 2 0 0 1-2-2v-3" }), h("path", { d: "M16 21h3a2 2 0 0 0 2-2v-3" })), h("span", null, this.screenshotPositioningText)), h("div", { class: "screenshot-positioner-actions" }, h("button", { type: "button", class: "feedback-modal-button screenshot-positioner-cancel", part: "screenshot-positioner-cancel-button", onClick: this.cancelScreenshotPositioning }, this.screenshotPositioningCancelText), h("button", { type: "button", class: "feedback-modal-button feedback-modal-button--submit screenshot-positioner-capture", part: "screenshot-positioner-capture-button", onClick: this.startScreenshotCapture, ref: (el) => (this.positionCaptureButtonRef = el) }, this.screenshotPositioningCaptureText)))), this.showCanvasEditor && (h("canvas-editor", { ref: (el) => (this.canvasEditorRef = el), exportparts: "overlay: canvas-editor-overlay, modal: canvas-editor-modal, header: canvas-editor-header, title: canvas-editor-title, toolbar: canvas-editor-toolbar, tool-button: canvas-editor-tool-button, cancel-button: canvas-editor-cancel-button, save-button: canvas-editor-save-button, content: canvas-editor-content, canvas: canvas-editor-canvas", "canvas-editor-title": this.screenshotEditorTitle, "canvas-editor-cancel-text": this.screenshotEditorCancelText, "canvas-editor-save-text": this.screenshotEditorSaveText, "screenshot-taking-text": this.screenshotTakingText, "screenshot-attached-text": this.screenshotAttachedText, "screenshot-button-text": this.screenshotButtonText, "escape-close": this.escapeClose ? 'true' : 'false', "click-outside-close": this.clickOutsideClose ? 'true' : 'false', "auto-start-screenshot": this.autoStartCapture, "existing-screenshot": this.encodedScreenshot || '', "edit-text-button-text": this.screenshotEditTextButtonText, "size-label-text": this.screenshotSizeLabelText, "border-label-text": this.screenshotBorderLabelText, "edit-text-prompt-text": this.screenshotEditTextPromptText, "screenshot-error-general": this.screenshotErrorGeneral, "screenshot-error-permission": this.screenshotErrorPermission, "screenshot-error-not-supported": this.screenshotErrorNotSupported, "screenshot-error-not-found": this.screenshotErrorNotFound, "screenshot-error-cancelled": this.screenshotErrorCancelled, "screenshot-error-browser-not-supported": this.screenshotErrorBrowserNotSupported, "screenshot-error-unexpected": this.screenshotErrorUnexpected, onScreenshotReady: this.handleScreenshotReady, onScreenshotCancelled: this.handleScreenshotCancelled, onScreenshotFailed: this.handleScreenshotError })), this.showScreenshotError && (h("div", { class: "screenshot-error-notification" }, h("div", { class: "screenshot-error-content" }, h("svg", { width: "20", height: "20", viewBox: "0 0 24 24", fill: "none", stroke: "currentColor", "stroke-width": "2", "stroke-linecap": "round", "stroke-linejoin": "round" }, h("circle", { cx: "12", cy: "12", r: "10" }), h("line", { x1: "15", y1: "9", x2: "9", y2: "15" }), h("line", { x1: "9", y1: "9", x2: "15", y2: "15" })), h("span", null, this.screenshotError), h("button", { class: "error-close-btn", onClick: () => (this.showScreenshotError = false), title: "Close" }, h("svg", { width: "16", height: "16", viewBox: "0 0 24 24", fill: "none", stroke: "currentColor", "stroke-width": "2", "stroke-linecap": "round", "stroke-linejoin": "round" }, h("line", { x1: "18", y1: "6", x2: "6", y2: "18" }), h("line", { x1: "6", y1: "6", x2: "18", y2: "18" })))))), this.showModal && !this.embedded && (h("div", { class: `feedback-overlay ${this.isAnimating ? 'feedback-overlay--visible' : ''}`, part: "overlay", "aria-hidden": "true", onClick: this.clickOutsideClose ? this.handleOverlayClick : undefined })), (this.showModal || preserveEmbeddedLayout) && (h("div", { class: `feedback-modal-content feedback-modal-content--${this.modalPosition} ${this.isAnimating ? 'feedback-modal-content--open' : ''} ${this.embedded ? 'feedback-modal-content--embedded' : ''} ${preserveEmbeddedLayout ? 'feedback-modal-content--capture-placeholder' : ''}`, part: "modal", role: this.embedded ? 'region' : 'dialog', "aria-modal": this.embedded ? undefined : 'true', "aria-hidden": preserveEmbeddedLayout ? 'true' : undefined, "aria-labelledby": "feedback-modal-title", tabindex: "-1", ref: (el) => (this.modalContent = el) }, h("div", { class: `feedback-modal-header ${(this.formSuccess && !this.successMessage) || (this.formError && !this.errorMessage)
        ? 'feedback-modal-header--no-content'
        : ''}`, part: "header" }, h("div", { class: "feedback-modal-header-content" }, !this.formSuccess && !this.formError ? (h("div", { class: "feedback-modal-header-text" }, h("span", { id: "feedback-modal-title", class: "feedback-modal-title", part: "title" }, this.modalTitle), !this.whitelabel && (h("span", { class: "feedback-modal-powered-by", part: "powered-by" }, "Powered by", ' ', h("a", { target: "_blank", href: "https://pushfeedback.com" }, "PushFeedback"))))) : this.formSuccess ? (h("span", { id: "feedback-modal-title", class: "feedback-modal-title", part: "title" }, this.modalTitleSuccess)) : (h("span", { id: "feedback-modal-title", class: "feedback-modal-title", part: "title" }, this.modalTitleError))), !this.embedded && (h("button", { class: "feedback-modal-close", part: "close-button", type: "button", "aria-label": this.closeButtonLabel, onClick: this.close }, h("svg", { xmlns: "http://www.w3.org/2000/svg", width: "22", height: "22", viewBox: "0 0 24 24", fill: "none", stroke: "#191919", "stroke-width": "2", "stroke-linecap": "round", "stroke-linejoin": "round", class: "feather feather-x" }, h("line", { x1: "18", y1: "6", x2: "6", y2: "18" }), h("line", { x1: "6", y1: "6", x2: "18", y2: "18" }))))), h("div", { class: "feedback-modal-body", part: "body" }, !this.formSuccess && !this.formError ? (h("form", { part: "form", onSubmit: this.handleSubmit }, !this.hideRating && (h("div", { class: "feedback-modal-rating", part: "rating" }, this.ratingMode === 'thumbs' ? (h("div", { class: "feedback-modal-rating-content" }, h("span", { class: "feedback-modal-input-heading", part: "rating-title" }, this.ratingPlaceholder), h("div", { class: "feedback-modal-rating-buttons feedback-modal-rating-buttons--thumbs", part: "rating-buttons" }, h("button", { type: "button", title: this.ratingPositiveLabel, "aria-label": this.ratingPositiveLabel, "aria-pressed": this.selectedRating === 1 ? 'true' : 'false', class: `feedback-modal-rating-button feedback-modal-rating-button--positive ${this.selectedRating === 1
        ? 'feedback-modal-rating-button--selected'
        : ''}`, part: "rating-button rating-button-positive", onClick: (event) => {
        event.preventDefault();
        this.handleRatingChange(1);
      } }, h("svg", { xmlns: "http://www.w3.org/2000/svg", width: "24", height: "24", viewBox: "0 0 24 24", fill: "none", stroke: "#5F6368", "stroke-width": "2", "stroke-linecap": "round", "stroke-linejoin": "round" }, h("path", { d: "M14 9V5a3 3 0 0 0-3-3l-4 9v11h11.28a2 2 0 0 0 2-1.7l1.38-9a2 2 0 0 0-2-2.3zM7 22H4a2 2 0 0 1-2-2v-7a2 2 0 0 1 2-2h3" }))), h("button", { type: "button", title: this.ratingNegativeLabel, "aria-label": this.ratingNegativeLabel, "aria-pressed": this.selectedRating === 5 ? 'true' : 'false', class: `feedback-modal-rating-button feedback-modal-rating-button--negative ${this.selectedRating === 5
        ? 'feedback-modal-rating-button--selected'
        : ''}`, part: "rating-button rating-button-negative", onClick: (event) => {
        event.preventDefault();
        this.handleRatingChange(5);
      } }, h("svg", { xmlns: "http://www.w3.org/2000/svg", width: "24", height: "24", viewBox: "0 0 24 24", fill: "none", stroke: "#5F6368", "stroke-width": "2", "stroke-linecap": "round", "stroke-linejoin": "round" }, h("path", { d: "M10 15v4a3 3 0 0 0 3 3l4-9V2H5.72a2 2 0 0 0-2 1.7l-1.38 9a2 2 0 0 0 2 2.3zm7-13h2.67A2.31 2.31 0 0 1 22 4v7a2.31 2.31 0 0 1-2.33 2H17" })))))) : (h("div", { class: "feedback-modal-rating-content" }, h("span", { class: "feedback-modal-input-heading", part: "rating-title" }, this.ratingStarsPlaceholder), h("div", { class: "feedback-modal-rating-buttons feedback-modal-rating-buttons--stars", part: "rating-buttons" }, [1, 2, 3, 4, 5].map((rating) => (h("button", { key: rating, type: "button", "aria-label": this.ratingStarLabel.replace('{rating}', String(rating)), "aria-pressed": this.selectedRating === rating ? 'true' : 'false', class: `feedback-modal-rating-button ${this.selectedRating >= rating
        ? 'feedback-modal-rating-button--selected'
        : ''}`, part: "rating-button", onClick: (event) => {
        event.preventDefault();
        this.handleRatingChange(rating);
      } }, h("svg", { xmlns: "http://www.w3.org/2000/svg", width: "28", height: "28", viewBox: "0 0 24 24", fill: "none", stroke: "#5F6368", "stroke-width": "2", "stroke-linecap": "round", "stroke-linejoin": "round" }, h("polygon", { points: "12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2" })))))))))), h("div", { class: "feedback-modal-text" }, h("textarea", { part: "message-input", placeholder: this.messagePlaceholder, value: this.formMessage, onInput: (event) => this.handleMessageInput(event) })), !this.hideEmail && (h("div", { class: "feedback-modal-email" }, h("input", { part: "email-input", placeholder: this.emailPlaceholder, type: "email", onInput: (event) => this.handleEmailInput(event), value: this.formEmail, required: this.isEmailRequired }))), h("div", { class: "feedback-verification" }, h("input", { type: "text", name: "verification", style: { display: 'none' }, onInput: (event) => this.handleVerification(event), value: this.formVerification })), !this.hidePrivacyPolicy && (h("div", { class: "feedback-modal-privacy", part: "privacy" }, h("input", { type: "checkbox", id: "privacyPolicy", onChange: (ev) => this.handleCheckboxChange(ev), required: true }), h("span", { innerHTML: sanitizeHtml(this.privacyPolicyText) }))), h("div", { class: `feedback-modal-buttons ${this.hideScreenshotButton ? 'single' : ''}`, part: "buttons" }, !this.hideScreenshotButton && (h("button", { type: "button", class: `feedback-modal-button feedback-modal-button--screenshot ${this.encodedScreenshot ? 'feedback-modal-button--active' : ''}`, part: "screenshot-button", onClick: this.openScreenShot, disabled: this.sending || this.takingScreenshot, ref: (el) => (this.screenshotButtonRef = el) }, this.encodedScreenshot && (h("div", { class: "screenshot-preview", onClick: this.openCanvasEditor }, h("img", { src: this.encodedScreenshot, alt: "Screenshot Preview" }))), !this.encodedScreenshot && !this.takingScreenshot && (h("svg", { xmlns: "http://www.w3.org/2000/svg", height: "24", viewBox: "0 -960 960 960", width: "24" }, h("path", { d: "M680-80v-120H560v-80h120v-120h80v120h120v80H760v120h-80ZM200-200v-200h80v120h120v80H200Zm0-360v-200h200v80H280v120h-80Zm480 0v-120H560v-80h200v200h-80Z" }))), this.takingScreenshot && (h("div", { class: "screenshot-loading" }, h("svg", { width: "16", height: "16", viewBox: "0 0 24 24", fill: "none", stroke: "#666", "stroke-width": "2", "stroke-linecap": "round", "stroke-linejoin": "round", class: "feather-loader" }, h("line", { x1: "12", y1: "2", x2: "12", y2: "6" }), h("line", { x1: "12", y1: "18", x2: "12", y2: "22" }), h("line", { x1: "4.93", y1: "4.93", x2: "7.76", y2: "7.76" }), h("line", { x1: "16.24", y1: "16.24", x2: "19.07", y2: "19.07" }), h("line", { x1: "2", y1: "12", x2: "6", y2: "12" }), h("line", { x1: "18", y1: "12", x2: "22", y2: "12" }), h("line", { x1: "4.93", y1: "19.07", x2: "7.76", y2: "16.24" }), h("line", { x1: "16.24", y1: "7.76", x2: "19.07", y2: "4.93" })))), this.takingScreenshot
      ? this.screenshotTakingText
      : this.encodedScreenshot
        ? this.screenshotAttachedText
        : this.screenshotButtonText)), h("button", { class: "feedback-modal-button feedback-modal-button--submit", part: "submit-button", type: "submit", disabled: this.sending }, this.sendButtonText)))) : this.formSuccess && !this.formError ? (h("div", { class: "feedback-modal-success" }, h("p", { class: "feedback-modal-message", part: "success-message" }, this.successMessage))) : this.formError && this.formErrorStatus == 404 ? (h("p", { class: "feedback-modal-message", part: "error-message" }, this.errorMessage404)) : this.formError && this.formErrorStatus == 401 ? (h("p", { class: "feedback-modal-message", part: "error-message" }, this.errorMessage401)) : this.formError && this.formErrorStatus == 403 ? (h("p", { class: "feedback-modal-message", part: "error-message" }, this.errorMessage403)) : this.formError ? (h("p", { class: "feedback-modal-message", part: "error-message" }, this.errorMessage)) : (h("span", null))), !this.formSuccess && !this.formError && (this.recaptchaEnabled || this.footerText) && (h("div", { class: "feedback-modal-footer", part: "footer" }, h("div", { class: "feedback-footer-combined" }, this.recaptchaEnabled && (h("span", { innerHTML: sanitizeHtml(this.recaptchaText) })), this.recaptchaEnabled && this.footerText && ' ', this.footerText && h("span", { innerHTML: sanitizeHtml(this.footerText) }))))))));
  }
  componentDidRender() {
    var _a;
    // A popover enters the browser's top layer, so transformed or clipped
    // ancestors cannot move the capture controls out of the viewport.
    if (((_a = this.positionerRef) === null || _a === void 0 ? void 0 : _a.isConnected) && this.positioningScreenshot && !this.showModal) {
      const positioner = this.positionerRef;
      if (positioner.showPopover && !positioner.matches(':popover-open')) {
        positioner.showPopover();
      }
    }
    if (this.shouldFocusPositionCapture && this.positioningScreenshot && !this.showModal) {
      this.shouldFocusPositionCapture = false;
      requestAnimationFrame(() => { var _a; return (_a = this.positionCaptureButtonRef) === null || _a === void 0 ? void 0 : _a.focus(); });
    }
    if (this.showModal) {
      requestAnimationFrame(() => {
        this.overlayVisible = true;
      });
    }
  }
  async openModal() {
    // Remember the trigger so focus can return there when the modal closes
    if (!this.embedded) {
      const active = document.activeElement;
      this.previouslyFocused = active && active !== document.body ? active : null;
    }
    this.positioningScreenshot = false;
    this.shouldFocusPositionCapture = false;
    this.showModal = true;
    this.focusModal();
    if (this.historyClose && !this.embedded && !this.historyEntryPushed) {
      const currentState = history.state && typeof history.state === 'object' ? history.state : {};
      const activeEntries = Array.isArray(currentState.pushfeedbackModalEntries)
        ? currentState.pushfeedbackModalEntries
        : [];
      history.pushState(Object.assign(Object.assign({}, currentState), { pushfeedbackModalEntries: [...activeEntries, this.historyEntryId] }), '');
      this.historyEntryPushed = true;
    }
    requestAnimationFrame(() => {
      requestAnimationFrame(() => {
        this.isAnimating = true;
      });
    });
  }
  static get is() { return "feedback-modal"; }
  static get encapsulation() { return "shadow"; }
  static get originalStyleUrls() {
    return {
      "$": ["feedback-modal.css"]
    };
  }
  static get styleUrls() {
    return {
      "$": ["feedback-modal.css"]
    };
  }
  static get properties() {
    return {
      "apiKey": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": "Optional API key sent with feedback submissions, for projects that\nrequire one. Sent as `Authorization: Api-Key <key>` on the feedback POST\nrequest only, never on the public config request. Only use keys scoped to\n`feedback:submit`: like any credential used by an embedded widget, the\nvalue is part of the page and readable by any script running on it, so it\nprovides server-side scoping and traceability rather than client-side\nsecrecy. Intended for internal or access-controlled pages."
        },
        "attribute": "api-key",
        "reflect": false,
        "defaultValue": "''"
      },
      "customFont": {
        "type": "boolean",
        "mutable": false,
        "complexType": {
          "original": "boolean",
          "resolved": "boolean",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "custom-font",
        "reflect": false,
        "defaultValue": "false"
      },
      "emailAddress": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "email-address",
        "reflect": false,
        "defaultValue": "''"
      },
      "hideEmail": {
        "type": "boolean",
        "mutable": false,
        "complexType": {
          "original": "boolean",
          "resolved": "boolean",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "hide-email",
        "reflect": false,
        "defaultValue": "false"
      },
      "isEmailRequired": {
        "type": "boolean",
        "mutable": false,
        "complexType": {
          "original": "boolean",
          "resolved": "boolean",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "is-email-required",
        "reflect": false,
        "defaultValue": "false"
      },
      "ratingMode": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "rating-mode",
        "reflect": false,
        "defaultValue": "'thumbs'"
      },
      "hasSelectedElement": {
        "type": "boolean",
        "mutable": true,
        "complexType": {
          "original": "boolean",
          "resolved": "boolean",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "has-selected-element",
        "reflect": true,
        "defaultValue": "false"
      },
      "hidePrivacyPolicy": {
        "type": "boolean",
        "mutable": false,
        "complexType": {
          "original": "boolean",
          "resolved": "boolean",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "hide-privacy-policy",
        "reflect": false,
        "defaultValue": "true"
      },
      "hideRating": {
        "type": "boolean",
        "mutable": false,
        "complexType": {
          "original": "boolean",
          "resolved": "boolean",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "hide-rating",
        "reflect": false,
        "defaultValue": "false"
      },
      "hideScreenshotButton": {
        "type": "boolean",
        "mutable": false,
        "complexType": {
          "original": "boolean",
          "resolved": "boolean",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "hide-screenshot-button",
        "reflect": false,
        "defaultValue": "false"
      },
      "screenshotPositioning": {
        "type": "boolean",
        "mutable": false,
        "complexType": {
          "original": "boolean",
          "resolved": "boolean",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": "Show the page-positioning step before capture outside embedded mode."
        },
        "attribute": "screenshot-positioning",
        "reflect": false,
        "defaultValue": "false"
      },
      "project": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "project",
        "reflect": false,
        "defaultValue": "''"
      },
      "showScreenshotMode": {
        "type": "boolean",
        "mutable": true,
        "complexType": {
          "original": "boolean",
          "resolved": "boolean",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "show-screenshot-mode",
        "reflect": true,
        "defaultValue": "false"
      },
      "showScreenshotTopBar": {
        "type": "boolean",
        "mutable": true,
        "complexType": {
          "original": "boolean",
          "resolved": "boolean",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "show-screenshot-top-bar",
        "reflect": true,
        "defaultValue": "false"
      },
      "showModal": {
        "type": "boolean",
        "mutable": true,
        "complexType": {
          "original": "boolean",
          "resolved": "boolean",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "show-modal",
        "reflect": true,
        "defaultValue": "false"
      },
      "rating": {
        "type": "number",
        "mutable": false,
        "complexType": {
          "original": "number",
          "resolved": "number",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "rating",
        "reflect": false
      },
      "metadata": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "''",
          "resolved": "\"\"",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "metadata",
        "reflect": false
      },
      "fetchData": {
        "type": "boolean",
        "mutable": false,
        "complexType": {
          "original": "boolean",
          "resolved": "boolean",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "fetch-data",
        "reflect": false,
        "defaultValue": "true"
      },
      "embedded": {
        "type": "boolean",
        "mutable": false,
        "complexType": {
          "original": "boolean",
          "resolved": "boolean",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "embedded",
        "reflect": false,
        "defaultValue": "false"
      },
      "clickOutsideClose": {
        "type": "boolean",
        "mutable": false,
        "complexType": {
          "original": "boolean",
          "resolved": "boolean",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "click-outside-close",
        "reflect": false,
        "defaultValue": "true"
      },
      "historyClose": {
        "type": "boolean",
        "mutable": false,
        "complexType": {
          "original": "boolean",
          "resolved": "boolean",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "history-close",
        "reflect": false,
        "defaultValue": "true"
      },
      "escapeClose": {
        "type": "boolean",
        "mutable": false,
        "complexType": {
          "original": "boolean",
          "resolved": "boolean",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "escape-close",
        "reflect": false,
        "defaultValue": "true"
      },
      "emailPlaceholder": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "email-placeholder",
        "reflect": false,
        "defaultValue": "'Email address (optional)'"
      },
      "errorMessage": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "error-message",
        "reflect": false,
        "defaultValue": "'Please try again later.'"
      },
      "errorMessage401": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "error-message-4-0-1",
        "reflect": false,
        "defaultValue": "'This project requires a valid API key to submit feedback. Check the api-key attribute.'"
      },
      "errorMessage403": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "error-message-4-0-3",
        "reflect": false,
        "defaultValue": "'The request URL does not match the one defined in PushFeedback for this project.'"
      },
      "errorMessage404": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "error-message-4-0-4",
        "reflect": false,
        "defaultValue": "'We could not find the provided project ID in PushFeedback.'"
      },
      "messagePlaceholder": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "message-placeholder",
        "reflect": false,
        "defaultValue": "'Share your thoughts...'"
      },
      "footerText": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "footer-text",
        "reflect": false,
        "defaultValue": "''"
      },
      "modalPosition": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "modal-position",
        "reflect": false,
        "defaultValue": "'center'"
      },
      "modalTitle": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "modal-title",
        "reflect": false,
        "defaultValue": "'Share your feedback'"
      },
      "modalTitleError": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "modal-title-error",
        "reflect": false,
        "defaultValue": "'Oops!'"
      },
      "modalTitleSuccess": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "modal-title-success",
        "reflect": false,
        "defaultValue": "'Thanks for your feedback!'"
      },
      "privacyPolicyText": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "privacy-policy-text",
        "reflect": false,
        "defaultValue": "\"I have read and expressly consent to the terms of the <a href='https://pushfeedback.com/privacy'>Privacy Policy</a>.\""
      },
      "ratingPlaceholder": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "rating-placeholder",
        "reflect": false,
        "defaultValue": "'Was this page helpful?'"
      },
      "ratingStarsPlaceholder": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "rating-stars-placeholder",
        "reflect": false,
        "defaultValue": "'How would you rate this page?'"
      },
      "sendButtonText": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "send-button-text",
        "reflect": false,
        "defaultValue": "'Send'"
      },
      "closeButtonLabel": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "close-button-label",
        "reflect": false,
        "defaultValue": "'Close feedback form'"
      },
      "ratingPositiveLabel": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "rating-positive-label",
        "reflect": false,
        "defaultValue": "'Yes'"
      },
      "ratingNegativeLabel": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "rating-negative-label",
        "reflect": false,
        "defaultValue": "'No'"
      },
      "ratingStarLabel": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "rating-star-label",
        "reflect": false,
        "defaultValue": "'Rate {rating} out of 5'"
      },
      "successMessage": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "success-message",
        "reflect": false,
        "defaultValue": "''"
      },
      "recaptchaText": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "recaptcha-text",
        "reflect": false,
        "defaultValue": "'This form is protected by reCAPTCHA and the Google <a href=\"https://policies.google.com/privacy\" target=\"_blank\" rel=\"noopener noreferrer\">Privacy Policy</a> and <a href=\"https://policies.google.com/terms\" target=\"_blank\" rel=\"noopener noreferrer\">Terms of Service</a> apply.'"
      },
      "screenshotAttachedText": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-attached-text",
        "reflect": false,
        "defaultValue": "'Screenshot attached'"
      },
      "screenshotButtonText": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-button-text",
        "reflect": false,
        "defaultValue": "'Add a screenshot'"
      },
      "screenshotTakingText": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-taking-text",
        "reflect": false,
        "defaultValue": "'Taking screenshot...'"
      },
      "screenshotPositioningText": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-positioning-text",
        "reflect": false,
        "defaultValue": "'Scroll to the area you want to capture.'"
      },
      "screenshotPositioningCaptureText": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-positioning-capture-text",
        "reflect": false,
        "defaultValue": "'Capture this view'"
      },
      "screenshotPositioningCancelText": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-positioning-cancel-text",
        "reflect": false,
        "defaultValue": "'Cancel'"
      },
      "screenshotEditTextButtonText": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-edit-text-button-text",
        "reflect": false,
        "defaultValue": "'Edit text'"
      },
      "screenshotEditorTitle": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-editor-title",
        "reflect": false,
        "defaultValue": "'Edit screenshot'"
      },
      "screenshotEditorCancelText": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-editor-cancel-text",
        "reflect": false,
        "defaultValue": "'Cancel'"
      },
      "screenshotEditorSaveText": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-editor-save-text",
        "reflect": false,
        "defaultValue": "'Save'"
      },
      "screenshotSizeLabelText": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-size-label-text",
        "reflect": false,
        "defaultValue": "'Size:'"
      },
      "screenshotBorderLabelText": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-border-label-text",
        "reflect": false,
        "defaultValue": "'Border:'"
      },
      "screenshotEditTextPromptText": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-edit-text-prompt-text",
        "reflect": false,
        "defaultValue": "'Edit text:'"
      },
      "screenshotErrorGeneral": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-error-general",
        "reflect": false,
        "defaultValue": "'Failed to capture screenshot.'"
      },
      "screenshotErrorPermission": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-error-permission",
        "reflect": false,
        "defaultValue": "'Permission denied. Please allow screen sharing to take screenshots.'"
      },
      "screenshotErrorNotSupported": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-error-not-supported",
        "reflect": false,
        "defaultValue": "'Screen capture is not supported in this browser.'"
      },
      "screenshotErrorNotFound": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-error-not-found",
        "reflect": false,
        "defaultValue": "'No screen sources available for capture.'"
      },
      "screenshotErrorCancelled": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-error-cancelled",
        "reflect": false,
        "defaultValue": "'Screenshot capture was cancelled.'"
      },
      "screenshotErrorBrowserNotSupported": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-error-browser-not-supported",
        "reflect": false,
        "defaultValue": "'Your browser does not support screen capture. Please use a browser like Chrome, Firefox, or Safari on desktop.'"
      },
      "screenshotErrorUnexpected": {
        "type": "string",
        "mutable": false,
        "complexType": {
          "original": "string",
          "resolved": "string",
          "references": {}
        },
        "required": false,
        "optional": false,
        "docs": {
          "tags": [],
          "text": ""
        },
        "attribute": "screenshot-error-unexpected",
        "reflect": false,
        "defaultValue": "'An unexpected error occurred. Please try again.'"
      }
    };
  }
  static get states() {
    return {
      "sending": {},
      "formMessage": {},
      "formEmail": {},
      "formSuccess": {},
      "formVerification": {},
      "formError": {},
      "formErrorStatus": {},
      "encodedScreenshot": {},
      "isPrivacyChecked": {},
      "whitelabel": {},
      "selectedRating": {},
      "overlayVisible": {},
      "isAnimating": {},
      "recaptchaEnabled": {},
      "recaptchaSiteKey": {},
      "takingScreenshot": {},
      "showScreenshotError": {},
      "screenshotError": {},
      "showCanvasEditor": {},
      "autoStartCapture": {},
      "positioningScreenshot": {}
    };
  }
  static get events() {
    return [{
        "method": "feedbackSent",
        "name": "feedbackSent",
        "bubbles": true,
        "cancelable": true,
        "composed": true,
        "docs": {
          "tags": [],
          "text": ""
        },
        "complexType": {
          "original": "{ feedback: any }",
          "resolved": "{ feedback: any; }",
          "references": {}
        }
      }, {
        "method": "feedbackError",
        "name": "feedbackError",
        "bubbles": true,
        "cancelable": true,
        "composed": true,
        "docs": {
          "tags": [],
          "text": ""
        },
        "complexType": {
          "original": "{ error: any }",
          "resolved": "{ error: any; }",
          "references": {}
        }
      }];
  }
  static get methods() {
    return {
      "openModal": {
        "complexType": {
          "signature": "() => Promise<void>",
          "parameters": [],
          "references": {
            "Promise": {
              "location": "global"
            },
            "HTMLElement": {
              "location": "global"
            }
          },
          "return": "Promise<void>"
        },
        "docs": {
          "text": "",
          "tags": []
        }
      }
    };
  }
  static get watchers() {
    return [{
        "propName": "showModal",
        "methodName": "handleShowModalChange"
      }];
  }
}
