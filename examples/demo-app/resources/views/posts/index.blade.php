<h1>Posts</h1>

@foreach ($posts as $post)
    <article>
        <h2>{{ $post->title }}</h2>
        <p>by {{ $post->author->name }} · {{ $post->comments()->count() }} comments</p>

        <ul>
            @foreach ($post->comments as $comment)
                <li>{{ $comment->author->name }}: {{ $comment->body }}</li>
            @endforeach
        </ul>
    </article>
@endforeach
