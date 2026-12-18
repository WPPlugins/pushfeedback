import { h } from '@stencil/core';
// Upper bound on waiting for the capture stream to produce video metadata,
// after which the stream is stopped so it cannot leak
const CAPTURE_TIMEOUT_MS = 10000;
const MIN_TEXT_SIZE = 8;
const MAX_TEXT_SIZE = 144;
export class CanvasEditor {
  constructor() {
    this.focusTextInput = false;
    this.pendingTextClick = null;
    this.handleKeyDown = (event) => {
      if (!this.showCanvasEditor || !this.escapeClose || event.key !== 'Escape') {
        return;
      }
      event.preventDefault();
      // The colour picker is a popup on top of the editor, so Escape dismisses
      // that first and leaves the editor (and any annotations) in place
      if (this.editingColorIndex !== -1) {
        this.editingColorIndex = -1;
        return;
      }
      // Deselect before closing, the way drawing tools do. Closing throws away
      // every annotation, so someone who has just selected one gets a cheap
      // Escape that only drops the selection rather than their work
      if (this.selectedAnnotation) {
        this.selectedAnnotation = null;
        this.redrawAnnotations();
        return;
      }
      // Same as the Cancel button: discards annotations and returns to the form
      this.closeCanvasEditor();
    };
    // Tracks whether the press that started this click landed on the backdrop.
    // Dragging an annotation and releasing past the edge of the editor fires a
    // click on the backdrop too, and that must not be read as "clicked outside".
    this.pressStartedOnOverlay = false;
    this.handleOverlayMouseDown = (event) => {
      this.pressStartedOnOverlay = event.target === event.currentTarget;
    };
    this.handleOverlayClick = (event) => {
      const startedOutside = this.pressStartedOnOverlay;
      this.pressStartedOnOverlay = false;
      if (!this.clickOutsideClose || !startedOutside || event.target !== event.currentTarget) {
        return;
      }
      // Closes the editor only. The feedback form reopens behind it, so a stray
      // click never dismisses the whole widget
      this.closeCanvasEditor();
    };
    this.openScreenShot = async () => {
      // Clear any previous annotations when taking a new screenshot
      this.annotations = [];
      this.currentAnnotation = null;
      this.isDrawing = false;
      this.hoveredAnnotation = null;
      // Hide any feedback buttons on the page
      this.hideAllFeedbackElements();
      try {
        // Wait a moment for UI to update before capturing
        await new Promise((resolve) => setTimeout(resolve, 100));
        const dataUrl = await this.captureViewportScreenshot();
        this.loadScreenshot(dataUrl);
      }
      catch (error) {
        this.handleScreenshotError(error);
      }
      finally {
        this.showAllFeedbackElements();
      }
    };
    this.hideAllFeedbackElements = () => {
      // Hide all feedback buttons and modals on the page
      const feedbackElements = document.querySelectorAll('feedback-button, feedback-modal');
      feedbackElements.forEach((element) => {
        element.style.visibility = 'hidden';
      });
    };
    this.showAllFeedbackElements = () => {
      // Show all feedback buttons and modals on the page
      const feedbackElements = document.querySelectorAll('feedback-button, feedback-modal');
      feedbackElements.forEach((element) => {
        element.style.visibility = 'visible';
      });
    };
    this.handleScreenshotError = (error) => {
      let errorMessage = this.screenshotErrorGeneral;
      if (error.name === 'NotAllowedError') {
        errorMessage += ' ' + this.screenshotErrorPermission;
      }
      else if (error.name === 'NotSupportedError') {
        errorMessage += ' ' + this.screenshotErrorNotSupported;
      }
      else if (error.name === 'NotFoundError') {
        errorMessage += ' ' + this.screenshotErrorNotFound;
      }
      else if (error.name === 'AbortError') {
        errorMessage += ' ' + this.screenshotErrorCancelled;
      }
      else if (error.message && error.message.includes('not supported')) {
        errorMessage += ' ' + this.screenshotErrorBrowserNotSupported;
      }
      else {
        errorMessage += ' ' + this.screenshotErrorUnexpected;
      }
      // Just emit the error to parent - don't show internal notification
      this.screenshotFailed.emit({ error: errorMessage });
    };
    this.closeCanvasEditor = () => {
      this.showCanvasEditor = false;
      this.screenshotCancelled.emit();
    };
    this.saveAnnotations = () => {
      if (!this.canvasContext || !this.canvasRef)
        return;
      this.finishTextEditing();
      // Selection outlines and resize handles belong to the editor only.
      this.selectedAnnotation = null;
      this.hoveredAnnotation = null;
      this.redrawAnnotations();
      this.screenshotReady.emit({ screenshot: this.canvasRef.toDataURL('image/png') });
      this.showCanvasEditor = false;
    };
    this.redrawAnnotations = () => {
      var _a;
      if (!this.canvasContext || !this.background)
        return;
      this.canvasContext.clearRect(0, 0, this.canvasRef.width, this.canvasRef.height);
      this.canvasContext.drawImage(this.background, 0, 0);
      this.annotations.forEach((annotation, index) => {
        var _a;
        if (index !== ((_a = this.textDraft) === null || _a === void 0 ? void 0 : _a.index))
          this.drawAnnotation(annotation);
      });
      if (!this.textDraft && ((_a = this.selectedAnnotation) === null || _a === void 0 ? void 0 : _a.type) === 'text') {
        this.drawTextSelectionIndicator(this.selectedAnnotation);
      }
    };
    this.drawAnnotation = (annotation) => {
      if (!this.canvasContext)
        return;
      this.canvasContext.strokeStyle = annotation.color;
      this.canvasContext.lineWidth = annotation.lineWidth;
      this.canvasContext.lineCap = 'round';
      this.canvasContext.lineJoin = 'round';
      switch (annotation.type) {
        case 'rectangle':
          this.canvasContext.strokeRect(annotation.startX, annotation.startY, annotation.width, annotation.height);
          // Draw selection indicator if this annotation is selected
          if (this.selectedAnnotation === annotation) {
            this.drawSelectionIndicator(annotation);
          }
          // Draw resize handles if this annotation is hovered
          if (this.hoveredAnnotation === annotation) {
            this.drawRectangleResizeHandles(annotation);
          }
          break;
        case 'line':
          this.canvasContext.beginPath();
          this.canvasContext.moveTo(annotation.startX, annotation.startY);
          this.canvasContext.lineTo(annotation.endX, annotation.endY);
          this.canvasContext.stroke();
          // Draw selection indicator if this annotation is selected
          if (this.selectedAnnotation === annotation) {
            this.drawSelectionIndicator(annotation);
          }
          // Draw resize handles if this annotation is hovered
          if (this.hoveredAnnotation === annotation) {
            this.drawLineResizeHandles(annotation);
          }
          break;
        case 'arrow':
          this.drawArrow(annotation.startX, annotation.startY, annotation.endX, annotation.endY);
          // Draw selection indicator if this annotation is selected
          if (this.selectedAnnotation === annotation) {
            this.drawSelectionIndicator(annotation);
          }
          // Draw resize handles if this annotation is hovered
          if (this.hoveredAnnotation === annotation) {
            this.drawLineResizeHandles(annotation);
          }
          break;
        case 'text': {
          const fontSize = annotation.fontSize || 24;
          this.canvasContext.fillStyle = annotation.color;
          this.canvasContext.font = `${fontSize}px Arial`;
          // Even at the minimum font size, a long label may exceed the image width.
          this.canvasContext.fillText(annotation.text, annotation.x, annotation.y, this.canvasRef.width);
          break;
        }
      }
    };
    // Draw selection indicator for shapes
    this.drawSelectionIndicator = (annotation) => {
      if (!this.canvasContext)
        return;
      // Save current context
      const originalStrokeStyle = this.canvasContext.strokeStyle;
      const originalLineWidth = this.canvasContext.lineWidth;
      // Draw selection outline
      this.canvasContext.strokeStyle = '#0070F4';
      this.canvasContext.lineWidth = 2;
      this.canvasContext.setLineDash([5, 5]);
      switch (annotation.type) {
        case 'rectangle':
          this.canvasContext.strokeRect(annotation.startX - 2, annotation.startY - 2, annotation.width + 4, annotation.height + 4);
          break;
        case 'line':
        case 'arrow':
          this.canvasContext.beginPath();
          this.canvasContext.moveTo(annotation.startX, annotation.startY);
          this.canvasContext.lineTo(annotation.endX, annotation.endY);
          this.canvasContext.stroke();
          break;
      }
      // Restore context
      this.canvasContext.setLineDash([]);
      this.canvasContext.strokeStyle = originalStrokeStyle;
      this.canvasContext.lineWidth = originalLineWidth;
    };
    this.drawTextSelectionIndicator = (annotation) => {
      const { left, top, right, bottom, scale } = this.textBounds(annotation);
      const ctx = this.canvasContext;
      ctx.save();
      ctx.strokeStyle = '#0070F4';
      ctx.lineWidth = 1.5 * scale;
      ctx.setLineDash([4 * scale, 3 * scale]);
      ctx.strokeRect(left, top, right - left, bottom - top);
      ctx.setLineDash([]);
      ctx.fillStyle = '#0070F4';
      ctx.strokeStyle = '#fff';
      const side = 12 * scale;
      ctx.fillRect(right - side / 2, bottom - side / 2, side, side);
      ctx.strokeRect(right - side / 2, bottom - side / 2, side, side);
      ctx.restore();
    };
    this.drawArrow = (fromX, fromY, toX, toY) => {
      const ctx = this.canvasContext;
      const dx = toX - fromX;
      const dy = toY - fromY;
      const length = Math.hypot(dx, dy);
      if (!length)
        return;
      // Draw one silhouette. A rounded stroke through the tip would blunt it.
      // Limit both the head and the shaft on short arrows.
      const head = Math.min(12 + ctx.lineWidth * 2, length * 0.55);
      const wing = Math.min(5 + ctx.lineWidth, head * 0.55);
      const radius = Math.min(ctx.lineWidth / 2, wing * 0.44);
      const neck = length - head * 0.8;
      ctx.save();
      ctx.translate(fromX, fromY);
      ctx.rotate(Math.atan2(dy, dx));
      ctx.fillStyle = ctx.strokeStyle;
      ctx.beginPath();
      ctx.moveTo(length, 0);
      ctx.lineTo(length - head, wing);
      ctx.lineTo(neck, radius);
      ctx.lineTo(0, radius);
      ctx.arc(0, 0, radius, Math.PI / 2, (3 * Math.PI) / 2);
      ctx.lineTo(neck, -radius);
      ctx.lineTo(length - head, -wing);
      ctx.closePath();
      ctx.fill();
      ctx.restore();
    };
    this.undoLastAnnotation = () => {
      if (this.selectedAnnotation === this.annotations[this.annotations.length - 1]) {
        this.selectedAnnotation = null;
      }
      this.annotations = this.annotations.slice(0, -1);
      this.redrawAnnotations();
    };
    this.deleteSelectedAnnotation = () => {
      if (this.selectedAnnotation) {
        const index = this.annotations.findIndex((a) => a === this.selectedAnnotation);
        if (index !== -1) {
          this.annotations = this.annotations.filter((_, i) => i !== index);
          this.selectedAnnotation = null;
          this.redrawAnnotations();
        }
      }
    };
    // Get text width for resize handle positioning
    this.getTextWidth = (text, fontSize) => {
      // Better text width calculation
      if (!this.canvasContext) {
        return text.length * fontSize * 0.6; // Fallback
      }
      // Use actual canvas measurement for accuracy
      const originalFont = this.canvasContext.font;
      this.canvasContext.font = `${fontSize}px Arial`;
      const width = this.canvasContext.measureText(text).width;
      this.canvasContext.font = originalFont;
      return width;
    };
    // Only the selected text label shows a resize handle.
    this.isPointInResizeHandle = (x, y, annotation) => {
      const handleSize = 8;
      switch (annotation.type) {
        case 'text': {
          if (annotation !== this.selectedAnnotation)
            return false;
          const { right, bottom, scale } = this.textBounds(annotation);
          return Math.abs(x - right) <= 10 * scale && Math.abs(y - bottom) <= 10 * scale;
        }
        case 'rectangle': {
          const right = annotation.startX + annotation.width;
          const bottom = annotation.startY + annotation.height;
          // Only check bottom-right corner handle
          return (x >= right - handleSize / 2 &&
            x <= right + handleSize / 2 &&
            y >= bottom - handleSize / 2 &&
            y <= bottom + handleSize / 2);
        }
        case 'line':
        case 'arrow': {
          // Check both endpoint handles
          const lineHandles = [
            { x: annotation.startX, y: annotation.startY, point: 'start' },
            { x: annotation.endX, y: annotation.endY, point: 'end' },
          ];
          for (const handle of lineHandles) {
            if (x >= handle.x - handleSize / 2 &&
              x <= handle.x + handleSize / 2 &&
              y >= handle.y - handleSize / 2 &&
              y <= handle.y + handleSize / 2) {
              return handle.point; // Return which endpoint was clicked
            }
          }
          return false;
        }
        default:
          return false;
      }
    };
    // Draw resize handles for rectangle annotation (only bottom-right corner)
    this.drawRectangleResizeHandles = (annotation) => {
      if (!this.canvasContext || annotation.type !== 'rectangle')
        return;
      const handleSize = 8;
      const right = annotation.startX + annotation.width;
      const bottom = annotation.startY + annotation.height;
      // Only draw bottom-right corner handle
      const handle = { x: right, y: bottom };
      // Draw the handle
      this.canvasContext.fillStyle = '#0070F4'; // Primary color
      this.canvasContext.strokeStyle = '#ffffff';
      this.canvasContext.lineWidth = 2;
      this.canvasContext.fillRect(handle.x - handleSize / 2, handle.y - handleSize / 2, handleSize, handleSize);
      this.canvasContext.strokeRect(handle.x - handleSize / 2, handle.y - handleSize / 2, handleSize, handleSize);
    };
    // Draw resize handles for line/arrow annotation
    this.drawLineResizeHandles = (annotation) => {
      if (!this.canvasContext || (annotation.type !== 'line' && annotation.type !== 'arrow'))
        return;
      const handleSize = 8;
      // Define handle positions (2 endpoints)
      const handles = [
        { x: annotation.startX, y: annotation.startY },
        { x: annotation.endX, y: annotation.endY }, // End point
      ];
      // Draw each handle
      this.canvasContext.fillStyle = '#0070F4'; // Primary color
      this.canvasContext.strokeStyle = '#ffffff';
      this.canvasContext.lineWidth = 2;
      handles.forEach((handle) => {
        this.canvasContext.fillRect(handle.x - handleSize / 2, handle.y - handleSize / 2, handleSize, handleSize);
        this.canvasContext.strokeRect(handle.x - handleSize / 2, handle.y - handleSize / 2, handleSize, handleSize);
      });
    };
    // Remember initial geometry so each move uses the full drag distance.
    this.startResize = (annotation, handle, startPos) => {
      this.isResizing = true;
      this.resizingAnnotation = annotation;
      this.resizeHandle = handle;
      this.dragStartPos = startPos;
      // Store original values for different annotation types
      if (annotation.type === 'rectangle') {
        this.resizeStartDimensions = { width: annotation.width, height: annotation.height };
      }
      else if (annotation.type === 'text') {
        this.resizeStartSize = annotation.fontSize;
        this.resizeStartDimensions = {
          width: this.getTextWidth(annotation.text, annotation.fontSize),
          height: annotation.fontSize * 1.2,
        };
      }
    };
    // Handle resize for different annotation types
    this.handleResize = (currentPos) => {
      if (!this.resizingAnnotation || !this.dragStartPos)
        return;
      const annotation = this.resizingAnnotation;
      const index = this.annotations.findIndex((a) => a === annotation);
      if (index === -1)
        return;
      const updatedAnnotation = Object.assign({}, annotation);
      switch (annotation.type) {
        case 'text': {
          // Project the drag onto the original diagonal to scale proportionally.
          const { width, height } = this.resizeStartDimensions;
          const dx = currentPos.x - this.dragStartPos.x;
          const dy = currentPos.y - this.dragStartPos.y;
          const ratio = 1 + (dx * width + dy * height) / (width * width + height * height);
          this.updateTextSize(Math.round(this.resizeStartSize * ratio));
          this.resizingAnnotation = this.selectedAnnotation;
          return;
        }
        case 'rectangle': {
          // Rectangle resize logic - only bottom-right corner
          const rectDeltaX = currentPos.x - this.dragStartPos.x;
          const rectDeltaY = currentPos.y - this.dragStartPos.y;
          // Update width and height based on original dimensions plus delta
          updatedAnnotation.width = Math.max(10, this.resizeStartDimensions.width + rectDeltaX);
          updatedAnnotation.height = Math.max(10, this.resizeStartDimensions.height + rectDeltaY);
          break;
        }
        case 'line':
        case 'arrow':
          // Line/arrow resize logic - move endpoints
          if (this.resizeHandle === 'start') {
            updatedAnnotation.startX = currentPos.x;
            updatedAnnotation.startY = currentPos.y;
          }
          else if (this.resizeHandle === 'end') {
            updatedAnnotation.endX = currentPos.x;
            updatedAnnotation.endY = currentPos.y;
          }
          break;
      }
      // Update annotation in array
      this.annotations[index] = updatedAnnotation;
      this.resizingAnnotation = updatedAnnotation;
      this.selectedAnnotation = updatedAnnotation;
      this.redrawAnnotations();
    };
    this.handleTextKeyDown = (event) => {
      event.stopPropagation();
      if (event.isComposing || (event.key !== 'Enter' && event.key !== 'Escape'))
        return;
      event.preventDefault();
      this.finishTextEditing(event.key === 'Escape');
    };
    this.handleCanvasMouseDown = (event) => {
      if (!this.canvasContext || !this.canvasRef || event.button !== 0)
        return;
      if (this.textDraft) {
        this.finishTextEditing();
        return;
      }
      this.editingColorIndex = -1;
      const coords = this.getCanvasCoordinates(event);
      // Check if clicking on existing annotation first
      const found = this.findAnnotationAt(coords.x, coords.y);
      if (found) {
        // A click can only grab a text handle that was already visible.
        const handle = this.isPointInResizeHandle(coords.x, coords.y, found.annotation);
        this.selectedAnnotation = found.annotation;
        this.redrawAnnotations();
        if (handle) {
          this.startResize(found.annotation, handle, coords);
          this.canvasRef.style.cursor = 'nwse-resize';
          return;
        }
        // Delay editing until release so dragging the label still moves it.
        if (found.annotation.type === 'text') {
          event.preventDefault();
          this.pendingTextClick = { x: event.clientX, y: event.clientY };
        }
        // Start dragging existing annotation
        if (!this.isDrawing) {
          this.isDragging = true;
          this.draggedAnnotation = found.annotation;
          this.dragStartPos = coords;
          this.canvasRef.style.cursor = 'grabbing';
          return;
        }
      }
      else {
        // Clear selection if clicking on empty space
        this.selectedAnnotation = null;
        this.redrawAnnotations();
      }
      if (this.canvasDrawingTool === 'text') {
        event.preventDefault();
        this.startTextEditing(coords);
        return;
      }
      this.isDrawing = true;
      this.currentAnnotation = {
        type: this.canvasDrawingTool,
        startX: coords.x,
        startY: coords.y,
        color: this.canvasDrawingColor,
        lineWidth: this.canvasLineWidth,
      };
    };
    this.handleCanvasMouseMove = (event) => {
      if (!this.canvasRef || this.textDraft)
        return;
      const coords = this.getCanvasCoordinates(event);
      // Handle resizing
      if (this.isResizing && this.resizingAnnotation) {
        this.handleResize(coords);
        return;
      }
      // Handle dragging existing annotation
      if (this.isDragging && this.draggedAnnotation && this.dragStartPos) {
        if (this.pendingTextClick) {
          const { x, y } = this.pendingTextClick;
          if (Math.hypot(event.clientX - x, event.clientY - y) < 3)
            return;
          this.pendingTextClick = null;
        }
        const deltaX = coords.x - this.dragStartPos.x;
        const deltaY = coords.y - this.dragStartPos.y;
        // Update annotation position
        const updatedAnnotation = Object.assign({}, this.draggedAnnotation);
        switch (updatedAnnotation.type) {
          case 'rectangle':
            updatedAnnotation.startX += deltaX;
            updatedAnnotation.startY += deltaY;
            break;
          case 'line':
          case 'arrow':
            updatedAnnotation.startX += deltaX;
            updatedAnnotation.startY += deltaY;
            updatedAnnotation.endX += deltaX;
            updatedAnnotation.endY += deltaY;
            break;
          case 'text':
            updatedAnnotation.x += deltaX;
            updatedAnnotation.y += deltaY;
            break;
        }
        // Update annotation in array
        const index = this.annotations.findIndex((a) => a === this.draggedAnnotation);
        if (index !== -1) {
          this.annotations[index] = updatedAnnotation;
          this.draggedAnnotation = updatedAnnotation;
          this.selectedAnnotation = updatedAnnotation;
        }
        this.dragStartPos = coords;
        this.redrawAnnotations();
        return;
      }
      // Handle drawing new annotation
      if (this.isDrawing && this.currentAnnotation) {
        if (this.canvasDrawingTool === 'rectangle') {
          this.currentAnnotation.width = coords.x - this.currentAnnotation.startX;
          this.currentAnnotation.height = coords.y - this.currentAnnotation.startY;
        }
        else {
          this.currentAnnotation.endX = coords.x;
          this.currentAnnotation.endY = coords.y;
        }
        this.redrawAnnotations();
        this.drawAnnotation(this.currentAnnotation);
        return;
      }
      // Handle hover states and cursor changes
      const found = this.findAnnotationAt(coords.x, coords.y);
      if (found) {
        if (this.isPointInResizeHandle(coords.x, coords.y, found.annotation)) {
          this.canvasRef.style.cursor = 'nwse-resize';
          this.hoveredAnnotation = found.annotation;
          this.redrawAnnotations();
          return;
        }
        // Regular hover over annotation
        this.canvasRef.style.cursor = found.annotation.type === 'text' ? 'text' : 'grab';
        if (this.hoveredAnnotation !== found.annotation) {
          this.hoveredAnnotation = found.annotation;
          this.redrawAnnotations();
        }
      }
      else {
        // No annotation under cursor
        this.canvasRef.style.cursor = 'crosshair';
        if (this.hoveredAnnotation) {
          this.hoveredAnnotation = null;
          this.redrawAnnotations();
        }
      }
    };
    this.handleCanvasMouseUp = (event) => {
      // Handle end of resizing
      if (this.isResizing) {
        this.isResizing = false;
        this.resizingAnnotation = null;
        this.dragStartPos = null;
        this.resizeHandle = false;
        this.resizeStartDimensions = null;
        if (this.canvasRef) {
          this.canvasRef.style.cursor = 'crosshair';
        }
        return;
      }
      // Handle end of dragging
      if (this.isDragging) {
        if (this.pendingTextClick && event.type === 'mouseup') {
          this.startTextEditing(this.draggedAnnotation, this.annotations.indexOf(this.draggedAnnotation));
        }
        this.pendingTextClick = null;
        this.isDragging = false;
        this.draggedAnnotation = null;
        this.dragStartPos = null;
        if (this.canvasRef) {
          this.canvasRef.style.cursor = 'crosshair';
        }
        return;
      }
      // Handle end of drawing
      if (!this.isDrawing || !this.currentAnnotation)
        return;
      this.isDrawing = false;
      const annotation = this.currentAnnotation;
      this.currentAnnotation = null;
      // A click with no drag never reaches mousemove, so the shape has no end
      // point or size. Committing it added an invisible annotation that could
      // not be selected, dragged or deleted, and it still consumed an undo step.
      if (this.isDegenerateAnnotation(annotation)) {
        this.redrawAnnotations();
        return;
      }
      this.annotations = [...this.annotations, annotation];
      this.redrawAnnotations();
    };
    // Convert screen coordinates to canvas coordinates
    this.getCanvasCoordinates = (event) => {
      if (!this.canvasRef)
        return { x: 0, y: 0 };
      const rect = this.canvasRef.getBoundingClientRect();
      // Calculate the scale factor between display size and actual canvas size
      const scaleX = this.canvasRef.width / rect.width;
      const scaleY = this.canvasRef.height / rect.height;
      const x = (event.clientX - rect.left) * scaleX;
      const y = (event.clientY - rect.top) * scaleY;
      return { x, y };
    };
    // Find annotation under mouse cursor
    this.findAnnotationAt = (x, y) => {
      var _a;
      // The corner extends beyond the text hit box and can overlap other shapes.
      if (((_a = this.selectedAnnotation) === null || _a === void 0 ? void 0 : _a.type) === 'text' &&
        this.isPointInResizeHandle(x, y, this.selectedAnnotation)) {
        return {
          annotation: this.selectedAnnotation,
          index: this.annotations.indexOf(this.selectedAnnotation),
        };
      }
      // Check in reverse order (top to bottom)
      for (let i = this.annotations.length - 1; i >= 0; i--) {
        const annotation = this.annotations[i];
        if (this.canvasDrawingTool === 'text' && annotation.type !== 'text')
          continue;
        if (this.isPointInAnnotation(x, y, annotation)) {
          return { annotation, index: i };
        }
      }
      return null;
    };
    // Check if point is within annotation bounds
    this.isPointInAnnotation = (x, y, annotation) => {
      const tolerance = 10; // Click tolerance
      switch (annotation.type) {
        case 'rectangle': {
          const left = Math.min(annotation.startX, annotation.startX + annotation.width);
          const right = Math.max(annotation.startX, annotation.startX + annotation.width);
          const top = Math.min(annotation.startY, annotation.startY + annotation.height);
          const bottom = Math.max(annotation.startY, annotation.startY + annotation.height);
          return (x >= left - tolerance &&
            x <= right + tolerance &&
            y >= top - tolerance &&
            y <= bottom + tolerance);
        }
        case 'line':
        case 'arrow': {
          // Distance from the point to the line *segment*, not to the infinite
          // line through it. The previous formula measured the infinite line, so
          // a click far past either end still counted as a hit, and a zero-length
          // segment divided by zero and gave NaN, leaving that annotation
          // impossible to select, drag or delete.
          // A click with no drag never reaches mousemove, so endX/endY are
          // undefined rather than equal to the start. Treat that as a segment
          // collapsed to its start point instead of letting NaN propagate.
          const endX = Number.isFinite(annotation.endX) ? annotation.endX : annotation.startX;
          const endY = Number.isFinite(annotation.endY) ? annotation.endY : annotation.startY;
          const dx = endX - annotation.startX;
          const dy = endY - annotation.startY;
          const lengthSquared = dx * dx + dy * dy;
          // Zero-length segment: t stays 0 and we measure to the single point
          let t = 0;
          if (lengthSquared > 0) {
            t = ((x - annotation.startX) * dx + (y - annotation.startY) * dy) / lengthSquared;
            t = Math.max(0, Math.min(1, t));
          }
          const closestX = annotation.startX + t * dx;
          const closestY = annotation.startY + t * dy;
          const distance = Math.hypot(x - closestX, y - closestY);
          return distance <= tolerance;
        }
        case 'text': {
          // Use actual text dimensions for better dragging
          const fontSize = annotation.fontSize || 24;
          const textWidth = this.getTextWidth(annotation.text, fontSize);
          const textHeight = fontSize;
          // Text bounding box (y coordinate is baseline, so subtract font size for top)
          const textLeft = annotation.x - tolerance;
          const textRight = annotation.x + textWidth + tolerance;
          const textTop = annotation.y - textHeight - tolerance;
          const textBottom = annotation.y + tolerance;
          return x >= textLeft && x <= textRight && y >= textTop && y <= textBottom;
        }
        default:
          return false;
      }
    };
    this.textDraft = null;
    this.canvasEditorTitle = 'Edit screenshot';
    this.canvasEditorCancelText = 'Cancel';
    this.canvasEditorSaveText = 'Save';
    this.screenshotTakingText = 'Taking screenshot...';
    this.screenshotAttachedText = 'Screenshot attached';
    this.screenshotButtonText = 'Take a screenshot';
    this.escapeClose = true;
    this.clickOutsideClose = true;
    this.autoStartScreenshot = false;
    this.existingScreenshot = '';
    this.editTextButtonText = 'Edit Text';
    this.sizeLabelText = 'Size:';
    this.borderLabelText = 'Border:';
    this.editTextPromptText = 'Edit text:';
    this.screenshotErrorGeneral = 'Failed to capture screenshot.';
    this.screenshotErrorPermission = 'Permission denied. Please allow screen sharing to take screenshots.';
    this.screenshotErrorNotSupported = 'Screen capture is not supported in this browser.';
    this.screenshotErrorNotFound = 'No screen sources available for capture.';
    this.screenshotErrorCancelled = 'Screenshot capture was cancelled.';
    this.screenshotErrorBrowserNotSupported = 'Your browser does not support screen capture. Please use a browser like Chrome, Firefox, or Safari on desktop.';
    this.screenshotErrorUnexpected = 'An unexpected error occurred. Please try again.';
    this.showCanvasEditor = false;
    this.canvasDrawingTool = 'rectangle';
    this.canvasDrawingColor = '#ff0000';
    this.canvasLineWidth = 3;
    this.canvasTextSize = 24;
    this.isDrawing = false;
    this.annotations = [];
    this.currentAnnotation = null;
    this.isDragging = false;
    this.draggedAnnotation = null;
    this.dragStartPos = null;
    this.editingColorIndex = -1;
    this.selectedAnnotation = null;
    this.isResizing = false;
    this.resizingAnnotation = null;
    this.resizeStartSize = 24;
    this.resizeStartDimensions = null;
    this.hoveredAnnotation = null;
    this.resizeHandle = false;
    this.defaultColors = ['#ff0000', '#16834f', '#0000ff', '#000000'];
  }
  componentDidLoad() {
    if (this.autoStartScreenshot) {
      this.openScreenShot();
    }
    else if (this.existingScreenshot) {
      this.loadScreenshot(this.existingScreenshot);
    }
    document.addEventListener('keydown', this.handleKeyDown);
  }
  componentDidRender() {
    var _a;
    // Paint the decoded image before promoting the overlay to the top layer.
    if (this.canvasRef && this.background && !this.canvasContext) {
      this.initializeCanvas();
    }
    if (this.focusTextInput && this.textInput && this.textDraft) {
      this.focusTextInput = false;
      this.textInput.value = this.textDraft.text;
      this.positionTextInput();
      this.textInput.focus({ preventScroll: true });
      this.textInput.select();
    }
    // The editor can be nested in an embedded widget beneath transformed or
    // clipped page content. The top layer keeps its overlay viewport-wide.
    if (this.showCanvasEditor && ((_a = this.overlayRef) === null || _a === void 0 ? void 0 : _a.isConnected)) {
      const overlay = this.overlayRef;
      if (overlay.showPopover && !overlay.matches(':popover-open')) {
        overlay.showPopover();
      }
    }
  }
  disconnectedCallback() {
    var _a;
    (_a = this.previewObserver) === null || _a === void 0 ? void 0 : _a.disconnect();
    document.removeEventListener('keydown', this.handleKeyDown);
  }
  async captureViewportScreenshot() {
    try {
      // Check if Screen Capture API is supported
      if (!navigator.mediaDevices || !navigator.mediaDevices.getDisplayMedia) {
        throw new Error('Screen Capture API is not supported in this browser');
      }
      // Request screen capture with preference for current tab
      const stream = await navigator.mediaDevices.getDisplayMedia({
        video: {
          mediaSource: 'screen',
          width: { ideal: window.innerWidth },
          height: { ideal: window.innerHeight },
        },
        audio: false,
        preferCurrentTab: true,
      });
      // Create video element to capture frame
      const video = document.createElement('video');
      video.srcObject = stream;
      video.autoplay = true;
      video.muted = true;
      return new Promise((resolve, reject) => {
        // If neither onloadedmetadata nor onerror ever fires, the promise would
        // never settle: the capture stream would stay live with the browser's
        // recording indicator on, and the widget would sit in "Taking
        // screenshot..." forever with no way back short of a page reload.
        let settled = false;
        const stopStream = () => {
          stream.getTracks().forEach((track) => track.stop());
        };
        const finish = (fn) => {
          if (settled) {
            return;
          }
          settled = true;
          clearTimeout(watchdog);
          video.onloadedmetadata = null;
          video.onerror = null;
          fn();
        };
        const watchdog = setTimeout(() => {
          finish(() => {
            stopStream();
            reject(new Error('Screenshot capture timed out'));
          });
        }, CAPTURE_TIMEOUT_MS);
        video.onloadedmetadata = () => {
          video.play();
          // Wait a moment for video to stabilize
          setTimeout(() => {
            try {
              // Create canvas to capture frame
              const canvas = document.createElement('canvas');
              canvas.width = video.videoWidth;
              canvas.height = video.videoHeight;
              const ctx = canvas.getContext('2d');
              ctx.drawImage(video, 0, 0);
              // Convert to data URL
              const dataUrl = canvas.toDataURL('image/png');
              finish(() => {
                stopStream();
                resolve(dataUrl);
              });
            }
            catch (error) {
              finish(() => {
                stopStream();
                reject(error);
              });
            }
          }, 100);
        };
        video.onerror = () => {
          finish(() => {
            stopStream();
            reject(new Error('Failed to load video for screenshot capture'));
          });
        };
      });
    }
    catch (error) {
      console.error('Screen capture failed:', error);
      throw error;
    }
  }
  loadScreenshot(source) {
    const img = new Image();
    img.onload = () => {
      this.background = img;
      this.showCanvasEditor = true;
    };
    img.onerror = () => this.handleScreenshotError(new Error('Invalid screenshot'));
    img.src = source;
  }
  initializeCanvas() {
    // Only the CSS preview scales. Drawing and export use the source pixels.
    this.canvasRef.width = this.background.naturalWidth;
    this.canvasRef.height = this.background.naturalHeight;
    this.canvasContext = this.canvasRef.getContext('2d');
    this.redrawAnnotations();
    if (typeof ResizeObserver !== 'undefined') {
      this.previewObserver = new ResizeObserver(() => {
        var _a;
        if (this.textDraft)
          this.positionTextInput();
        if (((_a = this.selectedAnnotation) === null || _a === void 0 ? void 0 : _a.type) === 'text')
          this.redrawAnnotations();
      });
      this.previewObserver.observe(this.canvasRef);
    }
  }
  // Keep the handle easy to grab even when a large screenshot is scaled down.
  textBounds(annotation) {
    const scale = this.canvasRef.width / (this.canvasRef.getBoundingClientRect().width || this.canvasRef.width);
    const padding = 4 * scale;
    const inset = 6 * scale;
    return {
      left: annotation.x - padding,
      top: annotation.y - annotation.fontSize - padding,
      right: Math.min(this.canvasRef.width - inset, annotation.x + this.getTextWidth(annotation.text, annotation.fontSize) + padding),
      bottom: Math.min(this.canvasRef.height - inset, annotation.y + annotation.fontSize * 0.2 + padding),
      scale,
    };
  }
  get activeColor() {
    var _a, _b;
    return (_b = (_a = this.selectedAnnotation) === null || _a === void 0 ? void 0 : _a.color) !== null && _b !== void 0 ? _b : this.canvasDrawingColor;
  }
  applyColor(color) {
    this.canvasDrawingColor = color;
    if (this.selectedAnnotation && this.selectedAnnotation.color !== color) {
      this.updateSelection({ color });
    }
  }
  handleColorSlotClick(index) {
    this.finishTextEditing();
    const color = this.defaultColors[index];
    const customize = color === this.activeColor && this.editingColorIndex !== index;
    this.editingColorIndex = customize ? index : -1;
    this.applyColor(color);
  }
  handleColorPickerInput(event) {
    event.stopPropagation();
    const index = this.editingColorIndex;
    if (index < 0)
      return;
    const color = event.target.value;
    this.defaultColors = this.defaultColors.map((slot, i) => (i === index ? color : slot));
    this.applyColor(color);
  }
  startTextEditing(point, index = -1) {
    var _a;
    this.focusTextInput = true;
    this.textDraft = { x: point.x, y: point.y, text: ((_a = this.annotations[index]) === null || _a === void 0 ? void 0 : _a.text) || '', index };
    if (index >= 0)
      this.redrawAnnotations();
  }
  positionTextInput() {
    var _a, _b;
    const canvas = this.canvasRef;
    const input = this.textInput;
    if (!input || !this.textDraft || !canvas)
      return;
    const draft = this.textDraft;
    const annotation = this.annotations[draft.index];
    const scale = canvas.getBoundingClientRect().width / canvas.width;
    const size = ((_a = annotation === null || annotation === void 0 ? void 0 : annotation.fontSize) !== null && _a !== void 0 ? _a : this.canvasTextSize) * scale;
    const width = Math.min(canvas.clientWidth, Math.max(24, Math.ceil(this.getTextWidth(input.value, size)) + 4));
    const x = Math.max(0, Math.min(draft.x * scale, canvas.clientWidth - width));
    const y = Math.max(0, Math.min(draft.y * scale - size * 0.95, canvas.clientHeight - size * 1.2));
    input.style.color = (_b = annotation === null || annotation === void 0 ? void 0 : annotation.color) !== null && _b !== void 0 ? _b : this.canvasDrawingColor;
    input.style.fontSize = size + 'px';
    input.style.width = width + 'px';
    input.style.left = canvas.offsetLeft + x + 'px';
    input.style.top = canvas.offsetTop + y + 'px';
  }
  finishTextEditing(cancel = false) {
    var _a;
    const draft = this.textDraft;
    if (!draft)
      return;
    this.textDraft = null;
    const text = (_a = this.textInput) === null || _a === void 0 ? void 0 : _a.value.trim();
    if (cancel || !text) {
      this.redrawAnnotations();
      return;
    }
    const annotation = draft.index < 0
      ? {
        type: 'text',
        x: draft.x,
        y: draft.y,
        text,
        color: this.canvasDrawingColor,
        fontSize: this.canvasTextSize,
      }
      : Object.assign(Object.assign({}, this.annotations[draft.index]), { text });
    this.keepTextInBounds(annotation);
    const next = [...this.annotations];
    next[draft.index < 0 ? next.length : draft.index] = annotation;
    this.annotations = next;
    this.selectedAnnotation = annotation;
    this.redrawAnnotations();
  }
  keepTextInBounds(label) {
    const requested = label.fontSize;
    const scale = Math.min(1, this.canvasRef.width / this.getTextWidth(label.text, requested), this.canvasRef.height / (requested * 1.25));
    label.fontSize = Math.max(MIN_TEXT_SIZE, Math.floor(requested * scale));
    const width = this.getTextWidth(label.text, label.fontSize);
    label.x = Math.max(0, Math.min(label.x, this.canvasRef.width - width));
    label.y = Math.max(label.fontSize, Math.min(label.y + label.fontSize - requested, this.canvasRef.height - label.fontSize * 0.25));
  }
  updateSelection(changes) {
    const index = this.annotations.indexOf(this.selectedAnnotation);
    if (index === -1)
      return;
    const updated = Object.assign(Object.assign({}, this.selectedAnnotation), changes);
    if (changes.fontSize !== undefined) {
      this.keepTextInBounds(updated);
      this.canvasTextSize = updated.fontSize;
    }
    this.hoveredAnnotation = null;
    this.annotations[index] = updated;
    this.selectedAnnotation = updated;
    this.redrawAnnotations();
  }
  updateTextSize(newSize) {
    const fontSize = Math.max(MIN_TEXT_SIZE, Math.min(MAX_TEXT_SIZE, newSize));
    const annotation = this.selectedAnnotation;
    if ((annotation === null || annotation === void 0 ? void 0 : annotation.type) !== 'text') {
      this.canvasTextSize = fontSize;
      return;
    }
    // Anchor the top left unless the enlarged text would cross an edge.
    this.updateSelection({ fontSize, y: annotation.y + fontSize - annotation.fontSize });
  }
  updateBorderWidth(newWidth) {
    const lineWidth = Math.max(1, Math.min(20, newWidth));
    this.canvasLineWidth = lineWidth;
    if (this.selectedAnnotation && this.selectedAnnotation.type !== 'text') {
      this.updateSelection({ lineWidth });
    }
  }
  selectTool(tool) {
    this.editingColorIndex = -1;
    this.canvasDrawingTool = tool;
    this.selectedAnnotation = null;
    this.redrawAnnotations();
  }
  // Whether a freshly drawn shape is too small to be worth keeping
  isDegenerateAnnotation(annotation) {
    const MIN_SIZE = 2; // canvas pixels
    if (annotation.type === 'line' || annotation.type === 'arrow') {
      if (!Number.isFinite(annotation.endX) || !Number.isFinite(annotation.endY)) {
        return true;
      }
      return (Math.hypot(annotation.endX - annotation.startX, annotation.endY - annotation.startY) <
        MIN_SIZE);
    }
    if (annotation.type === 'rectangle') {
      if (!Number.isFinite(annotation.width) || !Number.isFinite(annotation.height)) {
        return true;
      }
      return Math.abs(annotation.width) < MIN_SIZE && Math.abs(annotation.height) < MIN_SIZE;
    }
    return false;
  }
  render() {
    var _a, _b, _c, _d, _e, _f;
    return (h("div", { class: "canvas-editor-wrapper" }, this.showCanvasEditor && (h("div", { class: "canvas-editor-overlay", part: "overlay", ref: (el) => {
        this.overlayRef = el;
        el === null || el === void 0 ? void 0 : el.setAttribute('popover', 'manual');
      }, onMouseDown: this.handleOverlayMouseDown, onClick: this.handleOverlayClick }, h("div", { class: "canvas-editor-modal", part: "modal", role: "dialog", "aria-modal": "true", "aria-labelledby": "canvas-editor-title" }, h("div", { class: "canvas-editor-header", part: "header" }, h("div", { class: "canvas-editor-title", part: "title" }, h("h3", { id: "canvas-editor-title" }, this.canvasEditorTitle)), h("div", { class: "canvas-editor-toolbar", part: "toolbar" }, h("div", { class: "toolbar-section" }, h("div", { class: "tool-group" }, h("button", { class: `tool-btn ${this.canvasDrawingTool === 'rectangle' ? 'active' : ''}`, part: "tool-button", onClick: () => this.selectTool('rectangle'), title: "Rectangle" }, h("svg", { xmlns: "http://www.w3.org/2000/svg", width: "18", height: "18", viewBox: "0 0 24 24", fill: "none", stroke: "currentColor", "stroke-width": "2", "stroke-linecap": "round", "stroke-linejoin": "round", class: "lucide lucide-square" }, h("rect", { width: "18", height: "18", x: "3", y: "3", rx: "2" }))), h("button", { class: `tool-btn ${this.canvasDrawingTool === 'line' ? 'active' : ''}`, part: "tool-button", onClick: () => this.selectTool('line'), title: "Line" }, h("svg", { xmlns: "http://www.w3.org/2000/svg", width: "18", height: "18", viewBox: "0 0 24 24", fill: "none", stroke: "currentColor", "stroke-width": "2", "stroke-linecap": "round", "stroke-linejoin": "round", class: "lucide lucide-minus" }, h("path", { d: "M5 12h14" }))), h("button", { class: `tool-btn ${this.canvasDrawingTool === 'arrow' ? 'active' : ''}`, part: "tool-button", onClick: () => this.selectTool('arrow'), title: "Arrow" }, h("svg", { xmlns: "http://www.w3.org/2000/svg", width: "18", height: "18", viewBox: "0 0 24 24", fill: "none", stroke: "currentColor", "stroke-width": "2", "stroke-linecap": "round", "stroke-linejoin": "round", class: "lucide lucide-move-up-right" }, h("path", { d: "M13 5H19V11" }), h("path", { d: "M19 5L5 19" }))), h("button", { class: `tool-btn ${this.canvasDrawingTool === 'text' ? 'active' : ''}`, part: "tool-button", onClick: () => this.selectTool('text'), title: "Text" }, h("svg", { xmlns: "http://www.w3.org/2000/svg", width: "18", height: "18", viewBox: "0 0 24 24", fill: "none", stroke: "currentColor", "stroke-width": "2", "stroke-linecap": "round", "stroke-linejoin": "round", class: "lucide lucide-type" }, h("path", { d: "M12 4v16" }), h("path", { d: "M4 7V5a1 1 0 0 1 1-1h14a1 1 0 0 1 1 1v2" }), h("path", { d: "M9 20h6" }))), h("div", { class: "toolbar-divider" }), h("button", { class: "tool-btn undo-btn", part: "tool-button", onClick: this.undoLastAnnotation, disabled: this.annotations.length === 0, title: "Undo" }, h("svg", { xmlns: "http://www.w3.org/2000/svg", width: "18", height: "18", viewBox: "0 0 24 24", fill: "none", stroke: "currentColor", "stroke-width": "2", "stroke-linecap": "round", "stroke-linejoin": "round", class: "lucide lucide-undo" }, h("path", { d: "M3 7v6h6" }), h("path", { d: "M21 17a9 9 0 0 0-9-9 9 9 0 0 0-6 2.3L3 13" }))), this.selectedAnnotation && (h("button", { class: "tool-btn delete-btn", part: "tool-button", onClick: this.deleteSelectedAnnotation, title: "Delete" }, h("svg", { xmlns: "http://www.w3.org/2000/svg", width: "18", height: "18", viewBox: "0 0 24 24", fill: "none", stroke: "currentColor", "stroke-width": "2", "stroke-linecap": "round", "stroke-linejoin": "round", class: "lucide lucide-trash-2" }, h("path", { d: "M3 6h18" }), h("path", { d: "M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6" }), h("path", { d: "M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2" }), h("line", { x1: "10", x2: "10", y1: "11", y2: "17" }), h("line", { x1: "14", x2: "14", y1: "11", y2: "17" })))))), h("div", { class: "toolbar-section" }, h("div", { class: "color-palette" }, this.defaultColors.map((color, index) => (h("div", { class: "color-slot-wrapper" }, h("button", { class: `color-btn ${this.activeColor === color ? 'active' : ''} ${this.editingColorIndex === index ? 'editing' : ''}`, style: { backgroundColor: color }, "aria-label": `Color ${color}`, "aria-pressed": this.activeColor === color ? 'true' : 'false', "aria-expanded": this.editingColorIndex === index ? 'true' : 'false', onMouseDown: (event) => {
        // Keep the toolbar still until the click commits the draft.
        if (this.textDraft)
          event.preventDefault();
      }, onClick: () => this.handleColorSlotClick(index), title: this.activeColor === color ? 'Customize color' : color }, this.editingColorIndex === index && (h("svg", { width: "14", height: "14", viewBox: "0 0 24 24", fill: "none", stroke: "white", "stroke-width": "2" }, h("path", { d: "M21.174 6.812a1 1 0 0 0-3.986-3.987L3.842 16.174a2 2 0 0 0-.5.83l-1.321 4.352a.5.5 0 0 0 .623.622l4.353-1.32a2 2 0 0 0 .83-.497z" })))), this.editingColorIndex === index && (h("div", { class: "color-picker-dropdown" }, h("input", { type: "color", value: color, onInput: (e) => this.handleColorPickerInput(e), "aria-label": "Custom color", onClick: (e) => e.stopPropagation() })))))))), (this.selectedAnnotation || this.canvasDrawingTool) && (h("div", { class: "toolbar-section selected-annotation-controls" }, (((_a = this.selectedAnnotation) === null || _a === void 0 ? void 0 : _a.type) === 'text' ||
      (!this.selectedAnnotation && this.canvasDrawingTool === 'text')) && (h("div", { class: "font-size-control" }, h("label", null, this.sizeLabelText), h("input", { type: "range", min: MIN_TEXT_SIZE, max: MAX_TEXT_SIZE, "aria-label": this.sizeLabelText, value: ((_b = this.selectedAnnotation) === null || _b === void 0 ? void 0 : _b.fontSize) || this.canvasTextSize, onInput: (e) => this.updateTextSize(e.target.valueAsNumber), class: "size-slider" }), h("span", { class: "size-value" }, ((_c = this.selectedAnnotation) === null || _c === void 0 ? void 0 : _c.fontSize) || this.canvasTextSize, "px"))), (['rectangle', 'line', 'arrow'].includes((_d = this.selectedAnnotation) === null || _d === void 0 ? void 0 : _d.type) ||
      (!this.selectedAnnotation &&
        ['rectangle', 'line', 'arrow'].includes(this.canvasDrawingTool))) && (h("div", { class: "shape-controls" }, h("div", { class: "border-width-control" }, h("label", null, this.borderLabelText), h("input", { type: "range", min: "1", max: "20", value: ((_e = this.selectedAnnotation) === null || _e === void 0 ? void 0 : _e.lineWidth) || this.canvasLineWidth, onInput: (e) => this.updateBorderWidth(e.target.valueAsNumber), class: "size-slider" }), h("span", { class: "size-value" }, ((_f = this.selectedAnnotation) === null || _f === void 0 ? void 0 : _f.lineWidth) || this.canvasLineWidth, "px")))))), h("div", { class: "toolbar-section", onMouseDown: (event) => {
        // Committing a new label on blur can move these buttons before click.
        if (this.textDraft)
          event.preventDefault();
      } }, h("button", { class: "action-btn secondary", part: "cancel-button", onClick: this.closeCanvasEditor }, this.canvasEditorCancelText), h("button", { class: "action-btn primary", part: "save-button", onClick: this.saveAnnotations }, this.canvasEditorSaveText)))), h("div", { class: "canvas-editor-content", part: "content" }, h("canvas", { ref: (el) => (this.canvasRef = el), class: "annotation-canvas", part: "canvas", onMouseDown: this.handleCanvasMouseDown, onMouseMove: this.handleCanvasMouseMove, onMouseUp: this.handleCanvasMouseUp, onMouseLeave: this.handleCanvasMouseUp }), this.textDraft && (h("input", { class: "text-annotation-input", type: "text", autocomplete: "off", "aria-label": this.editTextPromptText, onInput: () => this.positionTextInput(), ref: (el) => (this.textInput = el), onKeyDown: this.handleTextKeyDown, onBlur: () => this.finishTextEditing() }))))))));
  }
  static get is() { return "canvas-editor"; }
  static get encapsulation() { return "shadow"; }
  static get originalStyleUrls() {
    return {
      "$": ["canvas-editor.css"]
    };
  }
  static get styleUrls() {
    return {
      "$": ["canvas-editor.css"]
    };
  }
  static get properties() {
    return {
      "canvasEditorTitle": {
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
        "attribute": "canvas-editor-title",
        "reflect": false,
        "defaultValue": "'Edit screenshot'"
      },
      "canvasEditorCancelText": {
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
        "attribute": "canvas-editor-cancel-text",
        "reflect": false,
        "defaultValue": "'Cancel'"
      },
      "canvasEditorSaveText": {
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
        "attribute": "canvas-editor-save-text",
        "reflect": false,
        "defaultValue": "'Save'"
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
      "autoStartScreenshot": {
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
        "attribute": "auto-start-screenshot",
        "reflect": false,
        "defaultValue": "false"
      },
      "existingScreenshot": {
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
        "attribute": "existing-screenshot",
        "reflect": false,
        "defaultValue": "''"
      },
      "editTextButtonText": {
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
        "attribute": "edit-text-button-text",
        "reflect": false,
        "defaultValue": "'Edit Text'"
      },
      "sizeLabelText": {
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
        "attribute": "size-label-text",
        "reflect": false,
        "defaultValue": "'Size:'"
      },
      "borderLabelText": {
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
        "attribute": "border-label-text",
        "reflect": false,
        "defaultValue": "'Border:'"
      },
      "editTextPromptText": {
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
        "attribute": "edit-text-prompt-text",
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
      "textDraft": {},
      "showCanvasEditor": {},
      "canvasDrawingTool": {},
      "canvasDrawingColor": {},
      "canvasLineWidth": {},
      "canvasTextSize": {},
      "isDrawing": {},
      "annotations": {},
      "currentAnnotation": {},
      "isDragging": {},
      "draggedAnnotation": {},
      "dragStartPos": {},
      "editingColorIndex": {},
      "selectedAnnotation": {},
      "isResizing": {},
      "resizingAnnotation": {},
      "resizeStartSize": {},
      "resizeStartDimensions": {},
      "hoveredAnnotation": {},
      "resizeHandle": {},
      "defaultColors": {}
    };
  }
  static get events() {
    return [{
        "method": "screenshotReady",
        "name": "screenshotReady",
        "bubbles": true,
        "cancelable": true,
        "composed": true,
        "docs": {
          "tags": [],
          "text": ""
        },
        "complexType": {
          "original": "{ screenshot: string }",
          "resolved": "{ screenshot: string; }",
          "references": {}
        }
      }, {
        "method": "screenshotCancelled",
        "name": "screenshotCancelled",
        "bubbles": true,
        "cancelable": true,
        "composed": true,
        "docs": {
          "tags": [],
          "text": ""
        },
        "complexType": {
          "original": "void",
          "resolved": "void",
          "references": {}
        }
      }, {
        "method": "screenshotFailed",
        "name": "screenshotFailed",
        "bubbles": true,
        "cancelable": true,
        "composed": true,
        "docs": {
          "tags": [],
          "text": ""
        },
        "complexType": {
          "original": "{ error: string }",
          "resolved": "{ error: string; }",
          "references": {}
        }
      }];
  }
}
