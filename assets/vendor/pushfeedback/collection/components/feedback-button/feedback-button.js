import { Host, h } from '@stencil/core';
import { SHARED_FEEDBACK_PROP_NAMES } from '../shared/prop-names';
import { feedbackError, getProjectConfiguration, submitFeedback } from '../../utils/api';
import { getRecaptchaToken, loadRecaptchaScript } from '../../utils/recaptcha';
export class FeedbackButton {
  constructor() {
    // Not @State: nothing in render() reads it, so a plain property avoids a
    // re-render every time the config fetch resolves.
    this.feedbackEventsEnabled = false;
    this.recaptchaEnabled = false;
    this.recaptchaSiteKey = null;
    this.apiKey = '';
    this.clickOutsideClose = true;
    this.customFont = false;
    this.emailAddress = '';
    this.historyClose = true;
    this.isEmailRequired = false;
    this.fetchData = true;
    this.hideEmail = false;
    this.hidePrivacyPolicy = true;
    this.hideRating = false;
    this.hideScreenshotButton = false;
    this.screenshotPositioning = true;
    this.modalPosition = 'center';
    this.project = '';
    this.rating = undefined;
    this.ratingMode = 'thumbs';
    this.emailPlaceholder = 'Email address (optional)';
    this.errorMessage = 'Please try again later.';
    this.errorMessage401 = 'This project requires a valid API key to submit feedback. Check the api-key attribute.';
    this.errorMessage403 = 'This request is not allowed. Check the project URL and API key permissions.';
    this.footerText = '';
    this.messagePlaceholder = 'Share your thoughts...';
    this.modalTitle = 'Share your feedback';
    this.modalTitleError = 'Oops!';
    this.modalTitleSuccess = 'Thanks for your feedback!';
    this.privacyPolicyText = "I have read and expressly consent to the terms of the <a href='https://pushfeedback.com/privacy'>Privacy Policy</a>.";
    this.ratingPlaceholder = 'Was this page helpful?';
    this.ratingStarsPlaceholder = 'How would you rate this page?';
    this.sendButtonText = 'Send';
    this.successMessage = '';
    this.recaptchaText = 'This form is protected by reCAPTCHA and the Google <a href="https://policies.google.com/privacy" target="_blank" rel="noopener noreferrer">Privacy Policy</a> and <a href="https://policies.google.com/terms" target="_blank" rel="noopener noreferrer">Terms of Service</a> apply.';
    this.screenshotAttachedText = 'Screenshot attached';
    this.screenshotButtonText = 'Take a screenshot';
    this.screenshotTakingText = 'Taking screenshot...';
    this.screenshotPositioningText = 'Scroll to the area you want to capture.';
    this.screenshotPositioningCaptureText = 'Capture';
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
    this.buttonPosition = 'default';
    this.buttonStyle = 'default';
    this.hideIcon = false;
    this.hideMobile = false;
    this.sessionId = '';
    this.metadata = '';
    this.submit = false;
    this.errorMessage404 = 'We could not find the provided project id in PushFeedback.';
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
  /** Load configuration for rating-only submissions and event capabilities. */
  async fetchProjectData() {
    this.feedbackEventsEnabled = false;
    this.projectConfigError = undefined;
    try {
      const data = await getProjectConfiguration(this.project, this.apiKey);
      this.feedbackEventsEnabled = data.feedbackEventsEnabled;
      this.recaptchaEnabled = data.recaptchaEnabled;
      this.recaptchaSiteKey = data.recaptchaSiteKey;
      if (this.recaptchaEnabled && this.recaptchaSiteKey) {
        loadRecaptchaScript(this.recaptchaSiteKey);
      }
    }
    catch (error) {
      this.projectConfigError = error;
    }
  }
  componentWillLoad() {
    if (!this.sessionId) {
      let storedSessionId = localStorage.getItem('pushfeedback_sessionid');
      if (!storedSessionId) {
        storedSessionId = this.generateRandomSessionId();
        localStorage.setItem('pushfeedback_sessionid', storedSessionId);
        this.sessionId = storedSessionId;
      }
    }
    else {
      localStorage.setItem('pushfeedback_sessionid', this.sessionId);
    }
    // Not awaited: the button must render immediately, and the answer is only
    // awaited before a rating-only submission starts.
    this.projectConfigRequest = this.fetchProjectData();
  }
  componentDidLoad() {
    if (this.buttonPosition === 'center-right' || this.buttonPosition === 'center-left') {
      const buttonContent = this.el.shadowRoot.querySelector('.feedback-button-content');
      let adjustement = 0;
      if (this.isSafariBrowser()) {
        adjustement = 5;
      }
      const offset = `${((buttonContent.offsetWidth + adjustement) / 2) * -1}px`;
      if (this.buttonPosition === 'center-right') {
        buttonContent.style.right = offset;
      }
      else {
        buttonContent.style.left = offset;
      }
    }
    if (!this.customFont) {
      this.loadInterFont();
    }
  }
  connectedCallback() {
    this.feedbackModal = document.createElement('feedback-modal');
    const props = [...SHARED_FEEDBACK_PROP_NAMES, 'metadata', 'errorMessage404'];
    props.forEach((prop) => {
      this.feedbackModal[prop] = this[prop];
    });
    document.body.appendChild(this.feedbackModal);
  }
  disconnectedCallback() {
    document.body.removeChild(this.feedbackModal);
  }
  generateRandomSessionId(length = 16) {
    return Math.random().toString(36).substr(2, length);
  }
  isSafariBrowser() {
    const isSafari = /safari/i.test(navigator.userAgent) && !/chrome/i.test(navigator.userAgent);
    return isSafari;
  }
  loadInterFont() {
    const link = document.createElement('link');
    link.href = 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500&display=swap';
    link.rel = 'stylesheet';
    document.head.appendChild(link);
  }
  showModal() {
    if (this.submit) {
      this.submitRatingFeedback();
    }
    else {
      this.feedbackModal.openModal();
    }
  }
  async submitRatingFeedback() {
    var _a;
    try {
      if (!this.projectConfigRequest)
        this.projectConfigRequest = this.fetchProjectData();
      await this.projectConfigRequest;
      if (this.projectConfigError) {
        this.projectConfigRequest = undefined;
        throw this.projectConfigError;
      }
      // Get reCAPTCHA token if enabled
      let recaptchaToken = null;
      if (this.recaptchaEnabled) {
        recaptchaToken = await getRecaptchaToken(this.recaptchaSiteKey);
        if (!recaptchaToken) {
          // If reCAPTCHA is enabled but token retrieval failed, emit error
          const response = {
            status: 500,
            message: 'Failed to verify reCAPTCHA. Please try again.',
          };
          this.emitFeedbackError(response);
          return;
        }
      }
      const body = Object.assign({ url: window.location.href, project: this.project, rating: (_a = this.rating) !== null && _a !== void 0 ? _a : -1, ratingMode: this.ratingMode, message: '', metadata: this.metadata, session: localStorage.getItem('pushfeedback_sessionid') || '' }, (recaptchaToken && { recaptchaToken }));
      const feedback = await submitFeedback(body, this.apiKey);
      this.emitFeedbackSent(feedback);
    }
    catch (error) {
      this.emitFeedbackError(feedbackError(error));
    }
  }
  render() {
    return (h(Host, null, h("button", { type: "button", class: `feedback-button-content feedback-button-content--${this.buttonStyle} feedback-button-content--${this.buttonPosition} ${this.customFont ? 'feedback-button-content--custom-font' : ''} ${this.hideMobile ? 'feedback-button-content--hide-mobile' : ''}`, part: "button", onClick: () => this.showModal() }, !this.hideIcon && this.buttonStyle != 'default' && (h("span", { class: "feedback-button-content-icon", part: "icon" }, h("svg", { xmlns: "http://www.w3.org/2000/svg", width: "16", height: "16", viewBox: "0 0 24 24", fill: "none", stroke: "#fff", "stroke-width": "2", "stroke-linecap": "round", "stroke-linejoin": "round", class: "icon-edit" }, h("path", { d: "M12 20h9" }), h("path", { d: "M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z" })))), h("slot", null))));
  }
  static get is() { return "feedback-button"; }
  static get encapsulation() { return "shadow"; }
  static get originalStyleUrls() {
    return {
      "$": ["feedback-button.css"]
    };
  }
  static get styleUrls() {
    return {
      "$": ["feedback-button.css"]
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
          "text": "Optional API key sent as `Authorization: Api-Key <key>` when reading v2\nconfiguration and submitting feedback. For protected projects, use a\nproject-restricted key with `projects_read` and `feedback_create`. The\nlegacy `feedback:submit` and `feedback_submit` names remain submission\naliases. Anyone who can view the page can read this key and the project's\nfull settings. Intended for internal or access-controlled pages; keep\nfeedback-reading, analytics, and management permissions server-side."
        },
        "attribute": "api-key",
        "reflect": false,
        "defaultValue": "''"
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
          "text": "Let visitors scroll before capturing a screenshot. Embedded forms always show this step."
        },
        "attribute": "screenshot-positioning",
        "reflect": false,
        "defaultValue": "true"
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
        "defaultValue": "'This request is not allowed. Check the project URL and API key permissions.'"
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
        "defaultValue": "'Take a screenshot'"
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
          "text": "Instruction shown while positioning the page for capture."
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
        "defaultValue": "'Capture'"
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
      },
      "buttonPosition": {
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
          "text": "Position of the button on the page. Valid values: `default`, `bottom-right`, `bottom-left`, `top-right`, `top-left`, `center-right` (vertical tab on the right edge) and `center-left` (vertical tab on the left edge). Any other value behaves like `default`."
        },
        "attribute": "button-position",
        "reflect": false,
        "defaultValue": "'default'"
      },
      "buttonStyle": {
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
        "attribute": "button-style",
        "reflect": false,
        "defaultValue": "'default'"
      },
      "hideIcon": {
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
        "attribute": "hide-icon",
        "reflect": false,
        "defaultValue": "false"
      },
      "hideMobile": {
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
        "attribute": "hide-mobile",
        "reflect": false,
        "defaultValue": "false"
      },
      "sessionId": {
        "type": "string",
        "mutable": true,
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
        "attribute": "session-id",
        "reflect": true,
        "defaultValue": "''"
      },
      "metadata": {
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
        "attribute": "metadata",
        "reflect": false,
        "defaultValue": "''"
      },
      "submit": {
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
        "attribute": "submit",
        "reflect": false,
        "defaultValue": "false"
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
        "defaultValue": "'We could not find the provided project id in PushFeedback.'"
      }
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
  static get elementRef() { return "el"; }
}
