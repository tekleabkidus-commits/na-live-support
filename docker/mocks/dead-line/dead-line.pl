#!/usr/bin/perl
# TEST FIXTURE, never part of a deployment (ADR 0052): the way to the database, whose line can DIE.
#
# Port 5432 passes every byte to the real Postgres and back. Port 5433 takes one word per connection and answers
# when it is done:
#
#   die       every connection that is open now dies without a word: the kernel throws away each packet that the
#             client or the server sends on it, so nothing is confirmed, not even a keep-alive question. For both that
#             is a network that broke, or a machine that is gone. The session at the server stays open until the
#             server notices by itself. A connection that is made later works.
#   break:<n> the line loses everything until one packet of a client is lost, and for <n> seconds more; then it is
#             well again. With 0 exactly one packet is lost. The answer comes when it is well again.
#   shut      from now on a NEW connection gets no answer at all (its first packet is thrown away)
#   open      a new connection is answered again
#   clean     ends every connection on both sides, opens the door
#
# tests/Support/Network/tcp-relay.php's ".deaf" is another case: there the program reads nothing, and the kernel goes
# on confirming. Linux lets only a "network admin" put such a filter on a TCP connection, so this is a service of
# its own, and the only one with that right.
use strict;
use warnings;
use IO::Select;
use IO::Socket::INET;
use Socket qw(:DEFAULT IPPROTO_TCP);

my $nothing = pack('S C C L', 0x06, 0, 0, 0); # BPF "return 0": keep no byte of any packet
my $filter = pack('S x6 P', 1, $nothing);
sub drop { setsockopt($_[0], SOL_SOCKET, 26, $filter) or die "no socket filter: $!\n" } # SO_ATTACH_FILTER
# What we sent and the client has not confirmed yet would be sent again and again; a dead line brings nothing.
sub settled { return unpack('L', substr(getsockopt($_[0], IPPROTO_TCP, 11), 24, 4)) == 0 } # TCP_INFO, tcpi_unacked
sub lost { return unpack('x32 L', getsockopt($_[0], SOL_SOCKET, 55)) } # SO_MEMINFO, the packets that were thrown away
sub pass { setsockopt($_[0], SOL_SOCKET, 27, pack('i', 0)) or die "filter stays: $!\n" } # SO_DETACH_FILTER

my ($line, $control) = map { IO::Socket::INET->new(LocalPort => $_, Listen => 64, ReuseAddr => 1) or die "cannot listen: $!\n" } 5432, 5433;
my $select = IO::Select->new($line, $control);
my (%pair, %dead); # client => [client, server]; a socket of a dead line
my ($shut, $lasts) = (0, 0);
$SIG{PIPE} = 'IGNORE';

my %do = (
    die => sub {
        for my $pair (grep { !$dead{$_->[0]}++ } values %pair) {
            for my $side (@$pair) {
                select(undef, undef, undef, 0.005) until settled($side);
                drop($side);
            }
            $select->remove(@$pair);
        }
        return 'done';
    },
    break => sub {
        my @open = grep { !$dead{$_->[0]} } values %pair;
        my %before = map { $_->[0] => lost($_->[0]) } @open;
        drop($_) for map { @$_ } @open;
        my $waited = 0;
        until (grep { lost($_->[0]) > $before{$_->[0]} } @open) {
            select(undef, undef, undef, 0.005);
            last if ($waited += 0.005) > 40;
        }
        select(undef, undef, undef, $lasts) if $lasts > 0;
        pass($_) for map { @$_ } @open;
        return join ' ', 'lost', map { lost($_->[0]) - $before{$_->[0]} } @open;
    },
    shut     => sub { drop($line) unless $shut++; return 'done' },
    open     => sub { pass($line) if $shut; $shut = 0; return 'done' },
);
$do{clean} = sub {
    $do{open}->();
    for my $pair (values %pair) { $select->remove(@$pair); close $_ for @$pair; }
    (%pair, %dead) = ();
    return 'done';
};

while (1) {
    for my $socket ($select->can_read) {
        if ($socket == $control) {
            my $asker = $control->accept or next;
            my $word = <$asker> // '';
            $word =~ s/\s+//g;
            $lasts = $1 if $word =~ s/:(\d+)$//;
            print $asker ($do{$word} ? $do{$word}->() : 'unknown'), "\n";
            close $asker;
            last; # the list of this round may name sockets that are closed now
        }
        if ($socket == $line) {
            my $client = $line->accept or next;
            my $server = IO::Socket::INET->new(PeerAddr => $ENV{TARGET_HOST}, PeerPort => 5432) or next;
            $pair{$client} = [$client, $server];
            $select->add($client, $server);
            next;
        }
        my ($pair) = grep { $_->[0] == $socket || $_->[1] == $socket } values %pair or next;
        my $to = $pair->[0] == $socket ? $pair->[1] : $pair->[0];
        my $read = sysread($socket, my $bytes, 65536);
        if (!$read) {
            $select->remove(@$pair);
            delete $pair{$pair->[0]};
            close $_ for @$pair;
            last;
        }
        for (my $sent = 0; $sent < $read;) { $sent += syswrite($to, $bytes, $read - $sent, $sent) // last; }
    }
}
