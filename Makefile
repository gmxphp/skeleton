ifeq ($(strip $(MAKECMDGOALS)),)
.PHONY: __default
.DEFAULT_GOAL := __default
__default:
	@$(MAKE) -C ..
else
.DEFAULT:
	$(if $(FORWARDED),,@$(eval FORWARDED:=1)$(MAKE) -C .. $(MAKECMDGOALS))
	@:
endif