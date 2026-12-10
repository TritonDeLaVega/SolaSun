jQuery(document).ready(($) => {
	if (window.cynder_masked_keys_bound) return;
	window.cynder_masked_keys_bound = true;

	// Ensure the toggle control is keyboard-focusable and has a readable label.
	$(".masked-key-wrapper .toggle-mask-btn")
		.attr("role", "button")
		.attr("tabindex", "0")
		.attr("aria-label", cynder_hcp_admin.toggle_mask_title)
		.attr("title", cynder_hcp_admin.toggle_mask_title);

	function secureReveal($input, $btn) {
		const $wrapper = $input.closest(".masked-key-wrapper");
		const keyId = $wrapper.attr("data-key-id");
		const security = $wrapper.attr("data-security");
		const cachedVal = $input.data("real-value");

		if (typeof cachedVal !== "undefined") {
			$input.val(cachedVal);
			$input.prop("readonly", false);
			$btn.removeClass("dashicons-visibility").addClass("dashicons-hidden");
			return;
		}

		// Lock input while AJAX is in-flight
		$input.prop("readonly", true);
		$btn
			.removeClass("dashicons-visibility")
			.addClass("dashicons-update cynder-spinning");

		$.post(
			ajaxurl,
			{
				action: cynder_hcp_admin.reveal_action,
				key_id: keyId,
				security: security,
			},
			(response) => {
				$btn.removeClass("cynder-spinning");
				$input.prop("readonly", false);
				if (
					response.success &&
					response.data &&
					typeof response.data.key_value !== "undefined"
				) {
					const realVal = response.data.key_value;
					$input.data("real-value", realVal);
					$input.val(realVal);
					$btn.removeClass("dashicons-update").addClass("dashicons-hidden");
				} else {
					$btn
						.removeClass("dashicons-update cynder-spinning")
						.addClass("dashicons-visibility");
					const message =
						response && response.data && response.data.message
							? response.data.message
							: cynder_hcp_admin.error_msg;
					alert(message);
				}
			}
		).fail((xhr) => {
			$btn.removeClass("cynder-spinning");
			$input.prop("readonly", false);
			$btn.removeClass("dashicons-update").addClass("dashicons-visibility");
			var msg = cynder_hcp_admin.fail_msg;
			if (
				xhr.responseJSON &&
				xhr.responseJSON.data &&
				xhr.responseJSON.data.message
			) {
				msg = xhr.responseJSON.data.message;
			}
			alert(msg);
		});
	}

	$(document).on("click", ".masked-key-wrapper .toggle-mask-btn", function () {
		var $btn = $(this);
		var $input = $btn.siblings("input");

		if ($btn.hasClass("dashicons-visibility")) {
			secureReveal($input, $btn);
		} else {
			const realVal = $input.data("real-value") || $input.val();
			let maskedVal = "";
			if (realVal.length > 0) {
				if (realVal.length > 4) {
					maskedVal = "•".repeat(realVal.length - 4) + realVal.slice(-4);
				} else {
					maskedVal = "•".repeat(realVal.length);
				}
			}
			$input.val(maskedVal);
			$btn.removeClass("dashicons-hidden").addClass("dashicons-visibility");
		}
	});

	$(document).on("focus", ".masked-key-wrapper input", function () {
		var $input = $(this);
		var $wrapper = $input.closest(".masked-key-wrapper");

		if ($wrapper.attr("data-is-secret") === "true") return;

		var $btn = $input.siblings(".toggle-mask-btn");
		var val = $input.val();

		if (
			val.indexOf("\u2022") !== -1 &&
			$btn.length > 0 &&
			!$input.data("auto-reveal-attempted")
		) {
			$input.data("auto-reveal-attempted", true);
			secureReveal($input, $btn);
		}
	});

	$(document).on(
		"keydown",
		".masked-key-wrapper .toggle-mask-btn",
		function (e) {
			if (e.key === "Enter" || e.key === " ") {
				e.preventDefault();
				$(this).trigger("click");
			}
		}
	);

	$(document).on("input", ".masked-key-wrapper input", function () {
		var $input = $(this);
		var $wrapper = $input.closest(".masked-key-wrapper");
		var $btn = $input.siblings(".toggle-mask-btn");
		var val = $input.val();

		if (val.indexOf("\u2022") === -1) {
			$input.data("real-value", val);
			if (val.length > 0) {
				if ($wrapper.attr("data-is-secret") !== "true") {
					if ($btn.length === 0) {
						const $newBtn = $("<span/>", {
							class: "dashicons dashicons-hidden toggle-mask-btn",
							role: "button",
							tabindex: 0,
						})
							.attr({
								"aria-label": cynder_hcp_admin.toggle_mask_title,
								title: cynder_hcp_admin.toggle_mask_title,
							})
							.css({
								position: "absolute",
								right: "10px",
								cursor: "pointer",
								color: "#72777c",
								fontSize: "20px",
								width: "20px",
								height: "20px",
							});
						$input.after($newBtn);
					} else {
						$btn
							.removeClass("dashicons-visibility")
							.addClass("dashicons-hidden");
					}
				}
			} else {
				$btn.remove();
			}
		}
	});

	$(document).on("focus", ".masked-key-wrapper input", function () {
		var val = $(this).val();
		if (val.indexOf("\u2022") !== -1) {
			$(this).select();
		}
	});

	$(".masked-key-wrapper")
		.closest("form")
		.on("submit", () => {
			$(".masked-key-wrapper input").each(function () {
				var $input = $(this);
				var realVal = $input.data("real-value");
				var currentVal = $input.val();

				if (
					currentVal.indexOf("\u2022") !== -1 &&
					typeof realVal !== "undefined"
				) {
					$input.val(realVal);
				}
			});
		});
});
