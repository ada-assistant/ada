<?php

declare(strict_types=1);

namespace Ada\Cli\Completion;

use Symfony\Component\Console\Command\CompleteCommand;

/**
 * The completion scripts of Symfony Console, kept as strings: the phar only embeds what the
 * autoloader reaches, not the vendor's resource files. ScriptsTest fails when they drift from them.
 */
final class Scripts
{
    public const array SHELLS = ['bash', 'zsh', 'fish'];

    public static function for(string $shell): ?string
    {
        $template = self::template($shell);

        return null === $template ? null : str_replace(['{{ COMMAND_NAME }}', '{{ VERSION }}'], ['ada', CompleteCommand::COMPLETION_API_VERSION], $template);
    }

    public static function template(string $shell): ?string
    {
        return match ($shell) {
            'bash' => self::BASH,
            'zsh' => self::ZSH,
            'fish' => self::FISH,
            default => null,
        };
    }

    private const string BASH = <<<'SH'
# This file is part of the Symfony package.
#
# (c) Fabien Potencier <fabien@symfony.com>
#
# For the full copyright and license information, please view
# https://symfony.com/doc/current/contributing/code/license.html

_sf_{{ COMMAND_NAME }}() {

    # Use the default completion for shell redirect operators.
    for w in '>' '>>' '&>' '<'; do
        if [[ $w = "${COMP_WORDS[COMP_CWORD-1]}" ]]; then
            compopt -o filenames
            COMPREPLY=($(compgen -f -- "${COMP_WORDS[COMP_CWORD]}"))
            return 0
        fi
    done

    local sf_cmd="${COMP_WORDS[0]}"
    local sf_cmd_parts

    # for an alias, get the real command behind it, which may carry arguments
    sf_cmd_type=$(type -t $sf_cmd)
    if [[ $sf_cmd_type == "alias" ]]; then
        sf_cmd=$(alias $sf_cmd | sed -E "s/alias $sf_cmd='(.*)'/\1/")
        read -ra sf_cmd_parts <<< "$sf_cmd"
    elif [[ $sf_cmd_type == "file" ]]; then
        sf_cmd_parts=("$(type -p $sf_cmd)")
    else
        sf_cmd_parts=("$sf_cmd")
    fi

    # the command must be a function, an executable of the PATH or an executable file
    if [[ $sf_cmd_type != "function" ]] \
        && ! type -P "${sf_cmd_parts[0]}" > /dev/null \
        && [[ ! -x ${sf_cmd_parts[0]} ]] \
    ; then
        return 1
    fi

    # The bash-completion package provides the parsing of the current command line
    if ! declare -F _get_comp_words_by_ref > /dev/null; then
        >&2 echo "The completion of {{ COMMAND_NAME }} requires the \"bash-completion\" package to be installed and loaded."

        return 1
    fi

    # this must run with the default IFS: bash-completion 1.x, still shipped on
    # macOS, joins every word into a single one when IFS is a newline
    local cur prev words cword
    _get_comp_words_by_ref -n := cur prev words cword

    # Use newline as only separator to allow space in completion values
    local IFS=$'\n'

    local completecmd=("${sf_cmd_parts[@]}" "_complete" "--no-interaction" "-sbash" "-c$cword" "-a{{ VERSION }}")
    for w in "${words[@]}"; do
        w="${w//\\\\/\\}"
        # remove quotes from typed values
        quote="${w:0:1}"
        if [ "$quote" == \' ]; then
            w="${w%\'}"
            w="${w#\'}"
        elif [ "$quote" == \" ]; then
            w="${w%\"}"
            w="${w#\"}"
        fi
        # empty values are ignored
        if [ ! -z "$w" ]; then
            completecmd+=("-i$w")
        fi
    done

    local sfcomplete
    if sfcomplete=$(SHELL_VERBOSITY=0 "${completecmd[@]}" 2>&1); then
        local quote suggestions

        # for the "--option=value" form, the suggestions are the values: readline
        # keeps the "--option=" part, which is a word of its own for it
        if [[ "$cur" == -*=* ]]; then
            cur="${cur#*=}"
        fi

        # the first line can ask to complete the paths or the directories along
        # with the values. Readline then quotes the values the same way as paths.
        local paths="${sfcomplete%%$'\n'*}"
        if [[ "$paths" == :paths || "$paths" == :directories ]]; then
            # the word can start with a quote or contain escaped characters
            local word="$cur" s q
            [[ "${cur:0:1}" == [\'\"] ]] && word="${cur:1}"

            while IFS= read -r s; do
                printf -v q %q "$s"
                [[ -n "$s" && ( "$s" == "$word"* || "$q" == "$cur"* ) ]] && COMPREPLY+=("$s")
            done <<< "${sfcomplete#"$paths"}"

            compopt -o filenames 2> /dev/null
            if [[ "$paths" == :directories ]]; then
                _filedir -d
            else
                _filedir
            fi
            __ltrim_colon_completions "$cur"

            return 0
        fi

        quote=${cur:0:1}

        # Use single quotes by default if suggestions contains backslash (FQCN)
        if [ "$quote" == '' ] && [[ "$sfcomplete" =~ \\ ]]; then
            quote=\'
        fi

        if [ "$quote" == \' ]; then
            # single quotes: escape the single quotes contained in the values
            suggestions=$(for s in $sfcomplete; do
                s=${s//\'/\'\\\'\'}
                printf $'%q%q%q\n' "$quote" "$s" "$quote";
            done)
        elif [ "$quote" == \" ]; then
            # double quotes: double escaping for \ $ ` "
            suggestions=$(for s in $sfcomplete; do
                s=${s//\\/\\\\}
                s=${s//\$/\\\$}
                s=${s//\`/\\\`}
                s=${s//\"/\\\"}
                printf $'%q%q%q\n' "$quote" "$s" "$quote";
            done)
        else
            # no quotes: double escaping
            suggestions=$(for s in $sfcomplete; do printf $'%q\n' $(printf '%q' "$s"); done)
        fi
        COMPREPLY=($(IFS=$'\n' compgen -W "$suggestions" -- $(printf -- "%q" "$cur")))
        __ltrim_colon_completions "$cur"
    else
        if [[ "$sfcomplete" != *"Command \"_complete\" is not defined."* ]]; then
            >&2 echo
            >&2 echo $sfcomplete
        fi

        return 1
    fi
}

complete -F _sf_{{ COMMAND_NAME }} {{ COMMAND_NAME }}

SH;

    private const string ZSH = <<<'SH'
#compdef {{ COMMAND_NAME }}

# This file is part of the Symfony package.
#
# (c) Fabien Potencier <fabien@symfony.com>
#
# For the full copyright and license information, please view
# https://symfony.com/doc/current/contributing/code/license.html

#
# zsh completions for {{ COMMAND_NAME }}
#
# References:
#   - https://github.com/spf13/cobra/blob/master/zsh_completions.go
#   - https://github.com/symfony/symfony/blob/5.4/src/Symfony/Component/Console/Resources/completion.bash
#
_sf_{{ COMMAND_NAME }}() {
    local lastParam out comp sf_cmd
    local -a completions flagPrefix requestComp inputs files

    # The user could have moved the cursor backwards on the command-line.
    # We need to trigger completion from the $CURRENT location, so we need
    # to truncate the command-line ($words) up to the $CURRENT location.
    # (We cannot use $CURSOR as its value does not work when a command is an alias.)
    words=("${=words[1,CURRENT]}") lastParam=${words[-1]}

    # For zsh, when completing a flag with an = (e.g., {{ COMMAND_NAME }} -n=<TAB>)
    # completions must be prefixed with the flag
    setopt local_options BASH_REMATCH
    if [[ "${lastParam}" =~ '-.*=' ]]; then
        # We are dealing with a flag with an =
        flagPrefix=(-P "${BASH_REMATCH}")
    fi

    # Prepare the command to obtain completions. An alias is resolved here,
    # because the request is no longer read again by the shell.
    sf_cmd="${words[1]}"
    if [[ -n "${aliases[$sf_cmd]}" ]]; then
        requestComp=(${(z)aliases[$sf_cmd]})
    else
        requestComp=(${~sf_cmd})
    fi

    requestComp+=(_complete --no-interaction -szsh -a{{ VERSION }} "-c$((CURRENT-1))")

    for w in ${words[@]}; do
        w=$(printf -- '%b' "$w")
        # remove quotes from typed values
        quote="${w:0:1}"
        if [ "$quote" = \' ]; then
            w="${w%\'}"
            w="${w#\'}"
        elif [ "$quote" = \" ]; then
            w="${w%\"}"
            w="${w#\"}"
        fi
        # empty values are ignored
        if [ ! -z "$w" ]; then
            inputs+=("-i$w")
        fi
    done

    # Ensure at least 1 input
    if (( ! $#inputs )); then
        inputs=(-i' ')
    fi

    # The request is run without being read again by the shell, so that a
    # "$(...)" or a backtick typed on the command line is not executed
    out=$(SHELL_VERBOSITY=0 "${requestComp[@]}" "${inputs[@]}" 2>/dev/null)

    # The first line can ask to complete the paths or the directories along with the values
    case "${out%%$'\n'*}" in
        :paths)
            files=(_files)
            out="${out#:paths}"
            ;;
        :directories)
            files=(_directories)
            out="${out#:directories}"
            ;;
    esac

    while IFS='\n' read -r comp; do
        if [ -n "$comp" ]; then
            # If requested, completions are returned with a description.
            # The description is preceded by a TAB character.
            # For zsh's _describe, we need to use a : instead of a TAB.
            # We first need to escape any : as part of the completion itself.
            comp=${comp//:/\\:}
            local tab=$(printf '\t')
            comp=${comp//$tab/:}
            completions+=${comp}
        fi
    done < <(printf "%s\n" "${out[@]}")

    # Let inbuilt _describe handle completions
    _describe "completions" completions "${flagPrefix[@]}"
    local ret=$?

    # Let inbuilt _files or _directories complete the paths, after the "=" of an option
    if (( $#files )); then
        (( $#flagPrefix )) && compset -P '*='
        "${files[@]}" && ret=0
    fi

    return $ret
}

compdef _sf_{{ COMMAND_NAME }} {{ COMMAND_NAME }}

SH;

    private const string FISH = <<<'SH'
# This file is part of the Symfony package.
#
# (c) Fabien Potencier <fabien@symfony.com>
#
# For the full copyright and license information, please view
# https://symfony.com/doc/current/contributing/code/license.html

function _sf_{{ COMMAND_NAME }}
    set sf_cmd (commandline -o)
    set c (count (commandline -oc))

    # fish completes the whole "--option=value" token, so the option is prepended
    # to the suggestions to let fish filter them
    set flag_prefix ""
    if [ (count $sf_cmd) -gt $c ]; and string match -qr '^-[^=]*=' -- $sf_cmd[-1]
        set flag_prefix (string replace -r '=.*$' '=' -- $sf_cmd[-1])
    end

    set completecmd "$sf_cmd[1]" "_complete" "--no-interaction" "-sfish" "-a{{ VERSION }}"

    for i in $sf_cmd
        if [ $i != "" ]
            set completecmd $completecmd "-i$i"
        end
    end

    set completecmd $completecmd "-c$c"

    set sfcomplete (env SHELL_VERBOSITY=0 $completecmd)

    # the first line can ask to complete the paths or the directories along with the values
    set paths ""
    if contains -- "$sfcomplete[1]" :paths :directories
        set paths $sfcomplete[1]
        set -e sfcomplete[1]
    end

    for i in $sfcomplete
        echo "$flag_prefix$i"
    end

    # fish completes the paths, after the "=" of an option. "complete -C" reads the
    # token as typed, while __fish_complete_path ignores its quotes before fish 3.7.
    set token (commandline -ct)
    set token (string sub -s (math (string length -- "$flag_prefix") + 1) -- "$token")
    if [ "$paths" = ":paths" ]
        for i in (complete -C"'' $token")
            echo "$flag_prefix$i"
        end
    else if [ "$paths" = ":directories" ]
        for i in (__fish_complete_directories "$token")
            echo "$flag_prefix$i"
        end
    end
end

complete -c '{{ COMMAND_NAME }}' -a '(_sf_{{ COMMAND_NAME }})' -f

SH;
}
