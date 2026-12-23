"use client";

import { Component } from "react";

export default class WidgetErrorBoundary extends Component {
  constructor(props) {
    super(props);
    this.state = { hasError: false, message: "" };
  }

  static getDerivedStateFromError(error) {
    return {
      hasError: true,
      message: error?.message ? String(error.message) : "Neznana napaka komponente.",
    };
  }

  componentDidCatch() {
    // Error is intentionally isolated to this widget card; no secrets logged.
  }

  render() {
    if (this.state.hasError) {
      return (
        <div
          className="uvd-alert-item danger"
          role="alert"
          data-uvd-error-boundary={this.props.nodeId || "unknown"}
        >
          <strong>
            {this.props.locale === "en" ? "Component error isolated" : "Napaka komponente izolirana"}
          </strong>
          <div className="uvd-subtitle">{this.state.message}</div>
          <button
            type="button"
            className="uvd-btn"
            style={{ marginTop: 6 }}
            onClick={() => this.setState({ hasError: false, message: "" })}
          >
            {this.props.locale === "en" ? "Retry" : "Poskusi znova"}
          </button>
        </div>
      );
    }
    return this.props.children;
  }
}
